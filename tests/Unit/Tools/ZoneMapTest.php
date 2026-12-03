<?php

declare(strict_types=1);

namespace Zephyrus\Tests\Unit\Tools;

use PHPUnit\Framework\TestCase;
use Zephyrus\Tests\Tools\ChangeSelector;

final class ZoneMapTest extends TestCase
{
    private const array SKIPPED_ROOTS = ['vendor', '.git', '.claude', '.phpunit.cache', 'node_modules'];

    /** @var array<string, mixed> */
    private array $map;

    /** @var list<string> */
    private array $files;

    protected function setUp(): void
    {
        $root = dirname(__DIR__, 3);
        $this->map = require $root . '/tests/zones.php';
        $this->files = self::repositoryFiles($root);
    }

    public function testEverySourceFileBelongsToAZoneOrToTheFullList(): void
    {
        $globs = [...$this->map['full']];
        foreach ($this->map['zones'] as $zone) {
            $globs = [...$globs, ...$zone['sources']];
        }

        $orphans = array_filter(
            $this->files,
            fn (string $file): bool => str_starts_with($file, 'src/') && str_ends_with($file, '.php') && !self::matchesAny($globs, $file),
        );

        self::assertSame([], array_values($orphans));
    }

    public function testEveryTestFileIsSelectedByAZoneOrAGuard(): void
    {
        $globs = array_keys($this->map['guards']);
        foreach ($this->map['zones'] as $zone) {
            $globs = [...$globs, ...$zone['tests']];
        }

        $orphans = array_filter(
            $this->files,
            fn (string $file): bool => preg_match('#^tests/(Unit|Integration)/.*Test\.php$#', $file) === 1 && !self::matchesAny($globs, $file),
        );

        self::assertSame([], array_values($orphans));
    }

    public function testEveryGlobOfTheMapMatchesAnExistingFile(): void
    {
        $globs = [...$this->map['full'], ...$this->map['untested'], ...array_keys($this->map['guards'])];
        foreach ($this->map['guards'] as $triggers) {
            $globs = [...$globs, ...$triggers];
        }
        foreach ($this->map['zones'] as $zone) {
            $globs = [...$globs, ...$zone['sources'], ...$zone['tests']];
        }

        $dead = array_filter($globs, fn (string $glob): bool => !self::matchesAny([$glob], ...$this->files));

        self::assertSame([], array_values(array_unique($dead)));
    }

    /**
     * @param list<string> $globs
     */
    private static function matchesAny(array $globs, string ...$files): bool
    {
        foreach ($files as $file) {
            foreach ($globs as $glob) {
                if (ChangeSelector::matches($glob, $file)) {
                    return true;
                }
            }
        }

        return false;
    }

    /** @return list<string> */
    private static function repositoryFiles(string $root): array
    {
        $files = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveCallbackFilterIterator(
            new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
            static fn (\SplFileInfo $entry, string $key, \RecursiveDirectoryIterator $dir): bool => !in_array($entry->getFilename(), self::SKIPPED_ROOTS, true)
                || $dir->getSubPath() !== '',
        ));
        foreach ($iterator as $file) {
            $files[] = substr($file->getPathname(), strlen($root) + 1);
        }

        return $files;
    }
}
