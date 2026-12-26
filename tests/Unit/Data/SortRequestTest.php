<?php

declare(strict_types=1);

namespace Zephyrus\Tests\Unit\Data;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Zephyrus\Data\DatabaseException;
use Zephyrus\Data\SortRequest;

final class SortRequestTest extends TestCase
{
    public function testToSqlReturnsSafeOrderByFragment(): void
    {
        $sort = new SortRequest('name', 'desc');

        self::assertSame(' ORDER BY "name" DESC', $sort->toSql());
    }

    public function testToSqlQuotesDottedColumnName(): void
    {
        $sort = new SortRequest('users.name', 'ASC');

        self::assertSame(' ORDER BY "users"."name" ASC', $sort->toSql());
    }

    public function testDirectionIsNormalizedToUppercase(): void
    {
        $sort = new SortRequest('name', 'desc');

        self::assertSame('DESC', $sort->direction);
    }

    /** Pins a trap on purpose: without an allowlist, fromArray() accepts any identifier-shaped column. */
    public function testFromArrayReadsSnakeAndCamelKeysAndValidatesNothingWithoutAnAllowlist(): void
    {
        $snake = SortRequest::fromArray(['sort_by' => 'created_at', 'sort_dir' => 'ASC'], 'id');
        $camel = SortRequest::fromArray(['sortBy' => 'name', 'sortDir' => 'DESC'], 'id');
        $orderSnake = SortRequest::fromArray(['order_by' => 'updated_at', 'order' => 'DESC'], 'id');
        $orderCamel = SortRequest::fromArray(['orderBy' => 'email', 'direction' => 'ASC'], 'id');

        self::assertSame('created_at', $snake->column);
        self::assertSame('ASC', strtoupper($snake->direction));
        self::assertSame('name', $camel->column);
        self::assertSame('DESC', strtoupper($camel->direction));
        self::assertSame('updated_at', $orderSnake->column);
        self::assertSame('DESC', strtoupper($orderSnake->direction));
        self::assertSame('email', $orderCamel->column);
        self::assertSame('ASC', strtoupper($orderCamel->direction));

        $oracle = SortRequest::fromArray(['sort_by' => 'internal_risk_score'], 'id');
        self::assertSame('internal_risk_score', $oracle->column);
        self::assertSame(' ORDER BY "internal_risk_score" ASC', $oracle->toSql());

        $this->expectException(DatabaseException::class);
        $this->expectExceptionMessage('Invalid sort column');
        SortRequest::fromArray(['sort_by' => 'id" , (SELECT 1) --'], 'id');
    }

    public function testFromArrayFallsBackToTheDefaultWhenGivenAnAllowlist(): void
    {
        $rejected = SortRequest::fromArray(
            ['sort_by' => 'internal_risk_score', 'sort_dir' => 'DESC'],
            'id',
            allowedColumns: ['id', 'name'],
        );

        self::assertSame('id', $rejected->column);
        self::assertSame('DESC', $rejected->direction);

        $accepted = SortRequest::fromArray(
            ['sort_by' => 'name'],
            'id',
            allowedColumns: ['id', 'name'],
        );

        self::assertSame('name', $accepted->column);
    }

    public function testFromArrayWithAnEmptyAllowlistFallsBackToTheDefaultColumn(): void
    {
        $sort = SortRequest::fromArray(['sort_by' => 'name'], 'id', allowedColumns: []);

        self::assertSame('id', $sort->column);
    }

    public function testFromArrayPrioritizesSortKeysOverOrderAliases(): void
    {
        $sort = SortRequest::fromArray([
            'sort_by' => 'created_at',
            'order_by' => 'name',
            'sort_dir' => 'DESC',
            'order' => 'ASC',
        ], 'id');

        self::assertSame('created_at', $sort->column);
        self::assertSame('DESC', strtoupper($sort->direction));
    }

    public function testFromQuerySupportsOrderAliasesWithAllowlist(): void
    {
        $sort = SortRequest::fromQuery(
            ['order_by' => 'name', 'direction' => 'desc'],
            allowedColumns: ['id', 'name'],
            defaultColumn: 'id',
        );

        self::assertSame('name', $sort->column);
        self::assertSame('DESC', strtoupper($sort->direction));
    }

    public function testFromQuerySupportsCompactSortParameter(): void
    {
        $descending = SortRequest::fromQuery(
            ['sort' => '-name'],
            allowedColumns: ['id', 'name'],
            defaultColumn: 'id',
        );
        $ascending = SortRequest::fromQuery(
            ['sort' => 'created_at'],
            allowedColumns: ['id', 'created_at'],
            defaultColumn: 'id',
        );

        self::assertSame('name', $descending->column);
        self::assertSame('DESC', strtoupper($descending->direction));
        self::assertSame('created_at', $ascending->column);
        self::assertSame('ASC', strtoupper($ascending->direction));
    }

    public function testFromQueryCompactSortKeepsExplicitDirectionPrecedence(): void
    {
        $sort = SortRequest::fromQuery(
            ['sort' => '-name', 'sort_dir' => 'ASC'],
            allowedColumns: ['id', 'name'],
            defaultColumn: 'id',
        );

        self::assertSame('name', $sort->column);
        self::assertSame('ASC', strtoupper($sort->direction));
    }

    public function testFromQueryFallsBackToDefaultWhenColumnNotAllowed(): void
    {
        $sort = SortRequest::fromQuery(
            ['sort_by' => 'hacker_column', 'sort_dir' => 'DESC'],
            allowedColumns: ['id', 'name'],
            defaultColumn: 'id',
        );

        self::assertSame('id', $sort->column);
        self::assertSame('DESC', strtoupper($sort->direction));
    }

    public function testToArrayAndJsonSerializeReturnSameEnvelope(): void
    {
        $sort = new SortRequest('id', 'ASC');

        self::assertSame(['sort_by' => 'id', 'sort_dir' => 'ASC'], $sort->toArray());
        self::assertSame($sort->toArray(), $sort->jsonSerialize());
    }

    public function testInvalidColumnThrows(): void
    {
        $this->expectException(DatabaseException::class);
        $this->expectExceptionMessage('Invalid sort column');

        new SortRequest('drop table users;');
    }

    public function testColumnWithTrailingNewlineIsRejected(): void
    {
        $this->expectException(DatabaseException::class);
        $this->expectExceptionMessage('Invalid sort column');

        new SortRequest("name\n");
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unsafeColumns(): iterable
    {
        yield 'leading digit' => ['1name'];
        yield 'embedded space' => ['name desc'];
        yield 'leading space' => [' name'];
        yield 'leading dot' => ['.name'];
        yield 'leading dash' => ['-name'];
        yield 'trailing statement after an identifier' => ['id; DROP'];
        yield 'quote breakout' => ['id" DESC, (SELECT 1) --x'];
        yield 'empty' => [''];
    }

    #[DataProvider('unsafeColumns')]
    public function testAColumnThatIsNotAnIdentifierIsRefused(string $column): void
    {
        try {
            new SortRequest($column);
            self::fail('expected a refusal');
        } catch (DatabaseException $e) {
            self::assertSame('Query failed [sorting]: Invalid sort column', $e->getMessage());
        }
    }

    public function testAnInvalidDirectionIsRefusedWithTheWholeMessage(): void
    {
        try {
            new SortRequest('name', 'SIDEWAYS');
            self::fail('expected a refusal');
        } catch (DatabaseException $e) {
            self::assertSame('Query failed [sorting]: Sort direction must be ASC or DESC', $e->getMessage());
        }
    }

    /**
     * @return iterable<string, array{array<string, string>, string}>
     */
    public static function columnKeyPrecedence(): iterable
    {
        yield 'sort_by over sortBy' => [['sort_by' => 'a', 'sortBy' => 'b'], 'a'];
        yield 'sortBy over order_by' => [['sortBy' => 'b', 'order_by' => 'c'], 'b'];
        yield 'order_by over orderBy' => [['order_by' => 'c', 'orderBy' => 'd'], 'c'];
        yield 'orderBy alone' => [['orderBy' => 'd'], 'd'];
    }

    /**
     * @param array<string, string> $data
     */
    #[DataProvider('columnKeyPrecedence')]
    public function testTheColumnKeysAreReadInAFixedOrder(array $data, string $expected): void
    {
        self::assertSame($expected, SortRequest::fromArray($data, 'id')->column);
    }

    /**
     * @return iterable<string, array{array<string, string>, string}>
     */
    public static function directionKeyPrecedence(): iterable
    {
        yield 'sort_dir over sortDir' => [['sort_dir' => 'ASC', 'sortDir' => 'DESC'], 'ASC'];
        yield 'sortDir over direction' => [['sortDir' => 'ASC', 'direction' => 'DESC'], 'ASC'];
        yield 'direction over order' => [['direction' => 'ASC', 'order' => 'DESC'], 'ASC'];
        yield 'order alone' => [['order' => 'DESC'], 'DESC'];
    }

    /**
     * @param array<string, string> $data
     */
    #[DataProvider('directionKeyPrecedence')]
    public function testTheDirectionKeysAreReadInAFixedOrder(array $data, string $expected): void
    {
        self::assertSame($expected, SortRequest::fromArray($data, 'id')->direction);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function explicitDirectionKeys(): iterable
    {
        yield 'sort_dir' => ['sort_dir'];
        yield 'sortDir' => ['sortDir'];
        yield 'direction' => ['direction'];
        yield 'order' => ['order'];
    }

    #[DataProvider('explicitDirectionKeys')]
    public function testAnExplicitDirectionKeyOverridesTheCompactSortSign(string $key): void
    {
        $sort = SortRequest::fromQuery(
            ['sort' => '-name', $key => 'ASC'],
            allowedColumns: ['id', 'name'],
            defaultColumn: 'id',
        );

        self::assertSame('ASC', $sort->direction);
    }

    public function testTheCompactSortIsTrimmedBeforeItIsChecked(): void
    {
        $sort = SortRequest::fromQuery(
            ['sort' => ' name '],
            allowedColumns: ['id', 'name'],
            defaultColumn: 'id',
        );

        self::assertSame('name', $sort->column);
    }
}
