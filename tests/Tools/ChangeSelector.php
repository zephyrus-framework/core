<?php

declare(strict_types=1);

namespace Zephyrus\Tests\Tools;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/** Chooses the PHPUnit files a set of changed paths calls for, from the zone map. */
final class ChangeSelector
{
    private const array TEST_ROOTS = ['tests/Unit/', 'tests/Integration/'];

    /** @var list<string>|null */
    private ?array $testFiles = null;

    /** @var array<string, string> */
    private array $testContents = [];

    /**
     * @param array{zones: array<string, array{sources: list<string>, tests: list<string>}>, guards: array<string, list<string>>, untested: list<string>, full: list<string>} $map
     */
    public function __construct(private readonly string $root, private readonly array $map)
    {
    }

    /**
     * @param array<string, bool> $changes changed path => still exists in the working tree
     */
    public function select(array $changes): Selection
    {
        $files = [];
        $zones = [];
        $reasons = [];
        $full = false;
        $onlyUntested = true;

        foreach ($changes as $path => $exists) {
            $path = (string) $path;
            $picked = $this->selectPath($path, $exists);
            $reasons[$path] = $picked['reason'];
            if ($picked['full']) {
                $full = true;
            }
            if (!$picked['untested']) {
                $onlyUntested = false;
            }
            $files = [...$files, ...$picked['files']];
            $zones = [...$zones, ...$picked['zones']];
        }

        $files = array_values(array_unique($files));
        sort($files);
        $zones = array_values(array_unique($zones));
        sort($zones);

        if ($full || ($files === [] && !$onlyUntested)) {
            if (!$full) {
                $reasons['(selection)'] = 'full: the changed paths select no existing test file';
            }

            return new Selection(Selection::FULL, [], $zones, $reasons);
        }

        return new Selection($files === [] ? Selection::NONE : Selection::ZONES, $files, $zones, $reasons);
    }

    /**
     * @return array{files: list<string>, zones: list<string>, reason: string, full: bool, untested: bool}
     */
    private function selectPath(string $path, bool $exists): array
    {
        if (($glob = $this->firstMatch($path, $this->map['full'])) !== null) {
            return $this->result(reason: "full: matches $glob", full: true);
        }
        if ($this->isUnderTestRoot($path)) {
            return $this->selectTestPath($path, $exists);
        }

        $files = [];
        $zones = [];
        $notes = [];
        foreach ($this->map['zones'] as $name => $zone) {
            if ($this->firstMatch($path, $zone['sources']) === null) {
                continue;
            }
            $tests = $this->zoneTests($zone);
            if ($tests === []) {
                return $this->result(reason: "full: zone $name has no test file", full: true);
            }
            $declared = $exists ? $this->namingTests($path) : [];
            $files = [...$files, ...$tests, ...$declared];
            $zones[] = $name;
            $notes[] = "zone $name (" . count($tests) . ' tests' . ($declared === [] ? '' : ', ' . count($declared) . ' naming its classes') . ')';
        }
        if ($notes !== []) {
            foreach ($this->guardsFor($path) as $guard) {
                $files[] = $guard;
                $notes[] = "guard $guard";
            }

            return $this->result(files: $files, zones: $zones, reason: implode(', ', $notes));
        }
        if ($this->firstMatch($path, $this->map['untested']) !== null) {
            return $this->result(reason: 'untested: no PHPUnit test covers it', untested: true);
        }

        return $this->result(reason: 'full: unknown path', full: true);
    }

    /**
     * @return array{files: list<string>, zones: list<string>, reason: string, full: bool, untested: bool}
     */
    private function selectTestPath(string $path, bool $exists): array
    {
        if (str_ends_with($path, 'Test.php')) {
            return $exists
                ? $this->result(files: [$path], reason: 'test file')
                : $this->result(reason: 'deleted test file: selects nothing');
        }

        $files = [];
        $zones = [];
        foreach ($this->map['zones'] as $name => $zone) {
            if ($this->firstMatch($path, $zone['tests']) !== null) {
                $files = [...$files, ...$this->zoneTests($zone)];
                $zones[] = $name;
            }
        }

        return $files === []
            ? $this->result(reason: 'full: unknown test helper', full: true)
            : $this->result(files: $files, zones: $zones, reason: 'test helper of zone ' . implode(', ', $zones));
    }

    /**
     * @param list<string> $files
     * @param list<string> $zones
     * @return array{files: list<string>, zones: list<string>, reason: string, full: bool, untested: bool}
     */
    private function result(string $reason, array $files = [], array $zones = [], bool $full = false, bool $untested = false): array
    {
        return ['files' => $files, 'zones' => $zones, 'reason' => $reason, 'full' => $full, 'untested' => $untested];
    }

    /**
     * @param array{sources: list<string>, tests: list<string>} $zone
     * @return list<string>
     */
    private function zoneTests(array $zone): array
    {
        return array_values(array_filter(
            $this->testFiles(),
            fn (string $file): bool => $this->firstMatch($file, $zone['tests']) !== null,
        ));
    }

    /** @return list<string> */
    private function guardsFor(string $path): array
    {
        $guards = [];
        foreach ($this->map['guards'] as $test => $triggers) {
            if ($this->firstMatch($path, $triggers) !== null && is_file($this->root . '/' . $test)) {
                $guards[] = $test;
            }
        }

        return $guards;
    }

    /** @return list<string> */
    private function namingTests(string $path): array
    {
        $code = is_file($this->root . '/' . $path) ? (string) file_get_contents($this->root . '/' . $path) : '';
        $names = $this->declaredClasses($code);
        if ($names === []) {
            return [];
        }
        $pattern = '/(?<![\w\\\\])(?:' . implode('|', array_map(static fn (string $n): string => preg_quote($n, '/'), $names)) . ')(?![\w\\\\])/';

        return array_values(array_filter(
            $this->testFiles(),
            fn (string $file): bool => preg_match($pattern, $this->contentsOf($file)) === 1,
        ));
    }

    /** @return list<string> fully qualified names */
    private function declaredClasses(string $code): array
    {
        if (preg_match('/^namespace\s+([\w\\\\]+)\s*;/m', $code, $namespace) !== 1) {
            return [];
        }
        preg_match_all('/^\s*(?:(?:final|abstract|readonly)\s+)*(?:class|interface|trait|enum)\s+(\w+)/m', $code, $found);

        return array_map(static fn (string $short): string => $namespace[1] . '\\' . $short, $found[1]);
    }

    /** @return list<string> */
    private function testFiles(): array
    {
        if ($this->testFiles !== null) {
            return $this->testFiles;
        }
        $files = [];
        foreach (self::TEST_ROOTS as $dir) {
            if (!is_dir($this->root . '/' . $dir)) {
                continue;
            }
            $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(
                $this->root . '/' . $dir,
                FilesystemIterator::SKIP_DOTS,
            ));
            foreach ($iterator as $file) {
                if (str_ends_with($file->getPathname(), 'Test.php')) {
                    $files[] = substr($file->getPathname(), strlen($this->root) + 1);
                }
            }
        }
        sort($files);

        return $this->testFiles = $files;
    }

    private function contentsOf(string $file): string
    {
        return $this->testContents[$file] ??= (string) file_get_contents($this->root . '/' . $file);
    }

    private function isUnderTestRoot(string $path): bool
    {
        foreach (self::TEST_ROOTS as $dir) {
            if (str_starts_with($path, $dir)) {
                return true;
            }
        }

        return false;
    }

    /** @param list<string> $globs */
    private function firstMatch(string $path, array $globs): ?string
    {
        foreach ($globs as $glob) {
            if (self::matches($glob, $path)) {
                return $glob;
            }
        }

        return null;
    }

    public static function matches(string $glob, string $path): bool
    {
        $regex = strtr(preg_quote($glob, '#'), ['\*\*' => '.*', '\*' => '[^/]*', '\?' => '[^/]']);

        return preg_match('#^' . $regex . '$#', $path) === 1;
    }
}
