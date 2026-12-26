<?php

declare(strict_types=1);

namespace Zephyrus\Tests\Integration;

use PDO;
use PHPUnit\Framework\TestCase;
use Zephyrus\Data\Database;

final class DatabasePostgresReadTest extends TestCase
{
    private Database $db;

    protected function setUp(): void
    {
        $dsn = getenv('ZEPHYRUS_TEST_PGSQL_DSN');

        if ($dsn === false || $dsn === '') {
            self::markTestSkipped('ZEPHYRUS_TEST_PGSQL_DSN is not set.');
        }

        $this->db = new Database(new PDO($dsn));
    }

    public function testSelectValueReturnsAFalseBooleanColumnInsteadOfTheDefault(): void
    {
        self::assertFalse($this->db->selectValue('SELECT false', [], true));
    }

    public function testSelectValueReturnsANullColumnInsteadOfTheDefault(): void
    {
        self::assertNull($this->db->selectValue('SELECT NULL::text', [], 'default'));
    }

    public function testSelectBoolReadsAFalseBooleanColumn(): void
    {
        self::assertFalse($this->db->selectBool('SELECT false', [], true));
    }

    public function testTextArrayColumnKeepsCommasQuotesAndNullsInsideElements(): void
    {
        $rows = $this->db->select(
            "SELECT ARRAY['Rue du Pont, app. 4', 'Firmin \"Témoin\"', 'NULL', NULL]::text[] AS v",
        );

        self::assertSame(['Rue du Pont, app. 4', 'Firmin "Témoin"', 'NULL', null], $rows[0]->v);
    }

    public function testEmptyTextArrayColumnDecodesToAnEmptyList(): void
    {
        $rows = $this->db->select("SELECT '{}'::text[] AS v");

        self::assertSame([], $rows[0]->v);
    }
}
