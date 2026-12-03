<?php

declare(strict_types=1);

/**
 * Fast local check: lint, PHPStan and the PHPUnit files the change calls for.
 *
 *   composer test:changed -- [--base=<ref>] [--tip=<ref>] [--dry-run] [--replay=<n>]
 */

use Zephyrus\Tests\Tools\ChangeSelector;
use Zephyrus\Tests\Tools\Selection;

$root = dirname(__DIR__, 2);
require $root . '/vendor/autoload.php';

/**
 * @param list<string> $argv
 * @return array{0: int, 1: string, 2: string} exit code, stdout, stderr
 */
function run(array $argv, string $root): array
{
    $process = proc_open($argv, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root);
    if (!is_resource($process)) {
        fwrite(STDERR, "cannot start {$argv[0]}\n");
        exit(2);
    }
    $out = (string) stream_get_contents($pipes[1]);
    $err = (string) stream_get_contents($pipes[2]);

    return [proc_close($process), $out, $err];
}

/** @param list<string> $argv */
function git(array $argv, string $root): string
{
    [$code, $out, $err] = run(['git', ...$argv], $root);
    if ($code !== 0) {
        fwrite(STDERR, 'git ' . implode(' ', $argv) . ": $err");
        exit(2);
    }

    return $out;
}

function resolve(string $ref, string $root): string
{
    [$code, $out] = run(['git', 'rev-parse', '--verify', '--quiet', '--end-of-options', $ref . '^{commit}'], $root);
    if ($code !== 0) {
        fwrite(STDERR, "usage error: git cannot resolve '$ref'\n");
        exit(2);
    }

    return trim($out);
}

/** @return list<string> */
function nulSplit(string $output): array
{
    return $output === '' ? [] : explode("\0", rtrim($output, "\0"));
}

/**
 * @param list<string> $tokens name-status -z output: status, path, status, path...
 * @return list<string> changed paths
 */
function pathsOf(array $tokens): array
{
    $paths = [];
    for ($i = 1; $i < count($tokens); $i += 2) {
        $paths[] = $tokens[$i];
    }

    return $paths;
}

/** @param list<string> $paths @return array<string, bool> */
function withExistence(array $paths, string $root): array
{
    $changes = [];
    foreach (array_unique($paths) as $path) {
        $changes[$path] = file_exists($root . '/' . $path);
    }
    ksort($changes);

    return $changes;
}

/**
 * Runs a command, echoing its output as it comes.
 *
 * @param list<string> $argv
 * @return array{0: int, 1: string} exit code, captured stdout
 */
function stream(array $argv, string $root): array
{
    $process = proc_open($argv, [0 => STDIN, 1 => ['pipe', 'w'], 2 => STDERR], $pipes, $root);
    if (!is_resource($process)) {
        return [1, ''];
    }
    $captured = '';
    while (($line = fgets($pipes[1])) !== false) {
        echo $line;
        $captured .= $line;
    }

    return [proc_close($process), $captured];
}

function step(string $title): void
{
    echo "\n== $title\n";
}

$options = ['base' => 'dev', 'tip' => null, 'dry-run' => false, 'replay' => null];
foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--dry-run') {
        $options['dry-run'] = true;
    } elseif (preg_match('/^--(base|tip|replay)=(.+)$/', $arg, $m) === 1) {
        $options[$m[1]] = $m[2];
    } else {
        fwrite(STDERR, "usage error: unknown argument '$arg'\nusage: composer test:changed -- [--base=<ref>] [--tip=<ref>] [--dry-run] [--replay=<n>]\n");
        exit(2);
    }
}

$selector = new ChangeSelector($root, require $root . '/tests/zones.php');
$base = resolve((string) $options['base'], $root);

if ($options['replay'] !== null) {
    $limit = (int) $options['replay'];
    if ($limit < 1) {
        fwrite(STDERR, "usage error: --replay expects a positive number\n");
        exit(2);
    }
    exit(replay($selector, $base, $limit, $root));
}

if ($options['tip'] !== null) {
    $tip = resolve((string) $options['tip'], $root);
    $paths = pathsOf(nulSplit(git(['diff', '--name-status', '--no-renames', '-z', "$base..$tip"], $root)));
} else {
    $mergeBase = trim(git(['merge-base', $base, 'HEAD'], $root));
    $paths = [
        ...pathsOf(nulSplit(git(['diff', '--name-status', '--no-renames', '-z', $mergeBase], $root))),
        ...nulSplit(git(['ls-files', '--others', '--exclude-standard', '-z'], $root)),
    ];
}
$changes = withExistence($paths, $root);
$selection = $selector->select($changes);

printSelection($selection, $changes === [] ? (string) $options['base'] : null);
$postgres = array_filter($selection->files, static fn (string $f): bool => str_ends_with($f, 'PostgresTest.php'));
if ($postgres !== [] && getenv('ZEPHYRUS_TEST_PGSQL_DSN') === false) {
    echo count($postgres) . " selected test file(s) need PostgreSQL and skip without ZEPHYRUS_TEST_PGSQL_DSN\n";
}
if ($options['dry-run']) {
    exit(0);
}

$started = microtime(true);
$red = false;

step('lint');
foreach ($changes as $path => $exists) {
    if ($exists && str_ends_with($path, '.php') && is_file($root . '/' . $path)) {
        [$code, $out, $err] = run(['php', '-l', $root . '/' . $path], $root);
        if ($code !== 0) {
            echo $out . $err;
            $red = true;
        }
    }
}
echo $red ? "lint failed\n" : "lint ok\n";

step('phpstan');
[$code] = stream([PHP_BINARY, $root . '/vendor/bin/phpstan', 'analyse', '--memory-limit=1G', '--no-progress'], $root);
$red = $red || $code !== 0;

$tests = 0;
$skipped = 0;
if ($selection->mode !== Selection::NONE) {
    step('phpunit');
    $command = [PHP_BINARY, $root . '/vendor/bin/phpunit', '--no-progress'];
    if ($selection->mode === Selection::ZONES) {
        $command = [...$command, '-c', $root . '/phpunit.xml', ...$selection->files];
    }
    [$code, $captured] = stream($command, $root);
    $clean = (string) preg_replace('/\e\[[0-9;]*m/', '', $captured);
    if (preg_match('/^OK \((\d+) tests?,/m', $clean, $m) === 1 || preg_match('/^Tests: (\d+),/m', $clean, $m) === 1) {
        $tests = (int) $m[1];
    }
    if (preg_match('/^Tests: \d+,.*Skipped: (\d+)/m', $clean, $m) === 1) {
        $skipped = (int) $m[1];
    }
    if ($tests > 0 && $skipped >= $tests) {
        echo 'every test that ran was skipped' . ($postgres !== [] && getenv('ZEPHYRUS_TEST_PGSQL_DSN') === false ? ': set ZEPHYRUS_TEST_PGSQL_DSN to run the PostgreSQL tests' : '') . "\n";
        $red = true;
    }
    $red = $red || $code !== 0 || $tests === 0;
}

printf(
    "test-changed: mode=%s paths=%d zones=%d files=%d tests=%d skipped=%d wall=%ss %s\n",
    $selection->mode,
    count($changes),
    count($selection->zones),
    count($selection->files),
    $tests,
    $skipped,
    round(microtime(true) - $started, 1),
    $red ? 'RED' : 'GREEN',
);
exit($red ? 1 : 0);

function printSelection(Selection $selection, ?string $unchangedSince): void
{
    echo "selection: mode={$selection->mode}\n";
    foreach ($selection->reasons as $path => $reason) {
        echo "  $path: $reason\n";
    }
    if ($unchangedSince !== null) {
        echo "no change since $unchangedSince: lint and PHPStan still run\n";
    } elseif ($selection->mode === Selection::NONE) {
        echo "only untested paths changed: lint and PHPStan judge it\n";
    }
    if ($selection->mode === Selection::ZONES) {
        echo '  tests: ' . count($selection->files) . " file(s)\n";
        foreach ($selection->files as $file) {
            echo "    $file\n";
        }
    }
}

function replay(ChangeSelector $selector, string $base, int $limit, string $root): int
{
    $expected = $found = $byFull = 0;
    $misses = [];
    foreach (explode("\n", trim(git(['rev-list', '--no-merges', '-n', (string) $limit, $base], $root))) as $sha) {
        $paths = pathsOf(nulSplit(git(['diff-tree', '--root', '-r', '--no-commit-id', '--name-status', '--no-renames', '-z', $sha], $root)));
        $outside = array_values(array_filter($paths, static fn (string $p): bool => !str_starts_with($p, 'tests/')));
        $tests = array_values(array_filter(
            $paths,
            static fn (string $p): bool => preg_match('#^tests/(Unit|Integration)/.*Test\.php$#', $p) === 1 && is_file($root . '/' . $p),
        ));
        if ($outside === [] || $tests === []) {
            continue;
        }
        $selection = $selector->select(withExistence($outside, $root));
        foreach ($tests as $test) {
            $expected++;
            if ($selection->mode === Selection::FULL || in_array($test, $selection->files, true)) {
                $found++;
                $byFull += $selection->mode === Selection::FULL ? 1 : 0;
            } else {
                $misses[] = substr($sha, 0, 8) . " $test (from " . implode(', ', $outside) . ')';
            }
        }
    }

    printf("replay: recall %d/%d (%s%%), %d of them only through the FULL fallback\n", $found, $expected, $expected === 0 ? '100' : round(100 * $found / $expected, 1), $byFull);
    foreach ($misses as $miss) {
        echo "  miss: $miss\n";
    }

    return 0;
}
