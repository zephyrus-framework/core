<?php

declare(strict_types=1);

namespace Zephyrus\Tests\Unit\Tools;

use PHPUnit\Framework\TestCase;
use Zephyrus\Tests\Tools\ChangeSelector;
use Zephyrus\Tests\Tools\Selection;

final class ChangeSelectorTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/zephyrus-selector-' . bin2hex(random_bytes(6));
        $this->write('src/Zephyrus/Data/Database.php', "<?php\nnamespace Zephyrus\\Data;\nfinal class Database {}\n");
        $this->write('src/Zephyrus/Data/DatabaseSession.php', "<?php\nnamespace Zephyrus\\Data;\nfinal class DatabaseSession {}\n");
        $this->write('src/Zephyrus/Empty/Thing.php', "<?php\nnamespace Zephyrus\\Empty;\nfinal class Thing {}\n");
        $this->write('tests/Unit/Data/DatabaseTest.php', "<?php\nuse Zephyrus\\Data\\Database;\n");
        $this->write('tests/Unit/Data/OtherTest.php', "<?php\n");
        $this->write('tests/Unit/Data/Helper.php', "<?php\n");
        $this->write('tests/Unit/Session/OnlyNamesSessionTest.php', "<?php\nuse Zephyrus\\Data\\DatabaseSession;\n");
        $this->write('tests/Unit/Session/NamesDatabaseTest.php', "<?php\nuse Zephyrus\\Data\\Database;\n");
        $this->write('tests/Unit/GuardTest.php', "<?php\n");
    }

    protected function tearDown(): void
    {
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($files as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->root);
    }

    public function testASourceFileSelectsItsZoneTheTestsNamingItsClassesAndItsGuards(): void
    {
        $selection = $this->select(['src/Zephyrus/Data/Database.php' => true]);

        self::assertSame(Selection::ZONES, $selection->mode);
        self::assertSame(['data'], $selection->zones);
        self::assertSame([
            'tests/Unit/Data/DatabaseTest.php',
            'tests/Unit/Data/OtherTest.php',
            'tests/Unit/GuardTest.php',
            'tests/Unit/Session/NamesDatabaseTest.php',
        ], $selection->files);
    }

    public function testAClassNameIsMatchedOnWordBoundariesOnly(): void
    {
        $selection = $this->select(['src/Zephyrus/Data/Database.php' => true]);

        self::assertNotContains('tests/Unit/Session/OnlyNamesSessionTest.php', $selection->files);
    }

    public function testADeletedSourceFileStillSelectsItsZoneTests(): void
    {
        $selection = $this->select(['src/Zephyrus/Data/Gone.php' => false]);

        self::assertSame(Selection::ZONES, $selection->mode);
        self::assertContains('tests/Unit/Data/OtherTest.php', $selection->files);
    }

    public function testATestFileSelectsItselfWhenItStillExists(): void
    {
        $selection = $this->select(['tests/Unit/Session/OnlyNamesSessionTest.php' => true]);

        self::assertSame(['tests/Unit/Session/OnlyNamesSessionTest.php'], $selection->files);
    }

    public function testADeletedTestAloneFallsBackToFullBecauseItSelectsNothing(): void
    {
        $selection = $this->select(['tests/Unit/Data/RemovedTest.php' => false]);

        self::assertSame(Selection::FULL, $selection->mode);
    }

    public function testADeletedTestBesideASourceSelectsNothingByItself(): void
    {
        $selection = $this->select(['tests/Unit/Data/RemovedTest.php' => false, 'src/Zephyrus/Data/Database.php' => true]);

        self::assertSame(Selection::ZONES, $selection->mode);
        self::assertNotContains('tests/Unit/Data/RemovedTest.php', $selection->files);
    }

    public function testATestHelperSelectsTheTestsOfTheZoneThatOwnsIt(): void
    {
        $selection = $this->select(['tests/Unit/Data/Helper.php' => true]);

        self::assertSame([
            'tests/Unit/Data/DatabaseTest.php',
            'tests/Unit/Data/OtherTest.php',
            'tests/Unit/Session/NamesDatabaseTest.php',
        ], $selection->files);
    }

    public function testAnUnknownPathFallsBackToFull(): void
    {
        $selection = $this->select(['tools/new-area/script.php' => true]);

        self::assertSame(Selection::FULL, $selection->mode);
        self::assertSame('full: unknown path', $selection->reasons['tools/new-area/script.php']);
    }

    public function testAFullPathFallsBackToFullEvenBesideAZonePath(): void
    {
        $selection = $this->select(['src/Zephyrus/Data/Database.php' => true, 'phpunit.xml' => true]);

        self::assertSame(Selection::FULL, $selection->mode);
    }

    public function testASourceInAZoneWithoutTestsFallsBackToFull(): void
    {
        $selection = $this->select(['src/Zephyrus/Empty/Thing.php' => true, 'src/Zephyrus/Data/Database.php' => true]);

        self::assertSame(Selection::FULL, $selection->mode);
    }

    public function testOnlyUntestedPathsSelectNothingAndSaySo(): void
    {
        $selection = $this->select(['README.md' => true, 'LICENSE' => true]);

        self::assertSame(Selection::NONE, $selection->mode);
        self::assertSame([], $selection->files);
    }

    public function testAnUntestedPathBesideAnUnselectingOneIsNotAnEmptyPass(): void
    {
        $selection = $this->select(['README.md' => true, 'tests/Unit/Data/RemovedTest.php' => false]);

        self::assertSame(Selection::FULL, $selection->mode);
    }

    public function testAGuardNeverSelectsForAPathNoZoneOwns(): void
    {
        foreach (['src/Zephyrus/Zzz.php', 'src/Zephyrus/NewArea/Thing.php'] as $path) {
            $selection = $this->select([$path => true]);

            self::assertSame(Selection::FULL, $selection->mode);
            self::assertSame('full: unknown path', $selection->reasons[$path]);
        }
    }

    public function testAZoneOwnedByAGuardTriggerSelectsItsTest(): void
    {
        $selection = $this->select(['infection.json5' => true]);

        self::assertSame(['tests/Unit/GuardTest.php'], $selection->files);
        self::assertSame(['infection'], $selection->zones);
    }

    public function testGlobStarsStayInADirectoryAndDoubleStarsCrossThem(): void
    {
        self::assertTrue(ChangeSelector::matches('src/**', 'src/a/b/c.php'));
        self::assertTrue(ChangeSelector::matches('tests/Unit/Core/*Test.php', 'tests/Unit/Core/AppTest.php'));
        self::assertFalse(ChangeSelector::matches('tests/Unit/Core/*Test.php', 'tests/Unit/Core/Config/AppTest.php'));
        self::assertFalse(ChangeSelector::matches('*.md', 'docs/README.md'));
    }

    /**
     * @param array<string, bool> $changes
     */
    private function select(array $changes): Selection
    {
        $map = [
            'zones' => [
                'data' => ['sources' => ['src/Zephyrus/Data/**'], 'tests' => ['tests/Unit/Data/**', 'tests/Unit/Session/NamesDatabaseTest.php']],
                'infection' => ['sources' => ['infection.json5'], 'tests' => ['tests/Unit/GuardTest.php']],
                'empty' => ['sources' => ['src/Zephyrus/Empty/**'], 'tests' => ['tests/Unit/Empty/**']],
            ],
            'guards' => ['tests/Unit/GuardTest.php' => ['src/**']],
            'untested' => ['*.md', 'LICENSE'],
            'full' => ['phpunit.xml'],
        ];

        return (new ChangeSelector($this->root, $map))->select($changes);
    }

    private function write(string $path, string $contents): void
    {
        $file = $this->root . '/' . $path;
        if (!is_dir(dirname($file))) {
            mkdir(dirname($file), 0777, true);
        }
        file_put_contents($file, $contents);
    }
}
