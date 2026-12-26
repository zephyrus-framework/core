<?php

declare(strict_types=1);

namespace Zephyrus\Data;

/** Base class of a domain broker: the SQL of one domain lives in a subclass, behind its own public methods. */
abstract class Broker
{
    public function __construct(protected readonly Database $db)
    {
    }

    /**
     * Returns every row, decoded by PostgreSQL column type; the elements of an array column stay strings, or null.
     *
     * @param array<int|string, mixed> $params
     * @return \stdClass[]
     * @throws DatabaseException on query failure.
     */
    protected function select(string $sql, #[\SensitiveParameter] array $params = []): array
    {
        return $this->db->select($sql, $params);
    }

    /**
     * Returns the first row, or null when no row matches.
     *
     * @param array<int|string, mixed> $params
     * @throws DatabaseException on query failure.
     */
    protected function selectOne(string $sql, #[\SensitiveParameter] array $params = []): ?\stdClass
    {
        return $this->db->selectOne($sql, $params);
    }

    /**
     * Returns the first column of the first row as PDO gives it, with no type conversion, or $default without a row.
     *
     * @param array<int|string, mixed> $params
     * @throws DatabaseException on query failure.
     */
    protected function selectValue(string $sql, #[\SensitiveParameter] array $params = [], mixed $default = null): mixed
    {
        return $this->db->selectValue($sql, $params, $default);
    }

    /**
     * Returns the first column of the first row cast to int, or $default without a row; NULL gives 0.
     *
     * @param array<int|string, mixed> $params
     */
    protected function selectInt(string $sql, #[\SensitiveParameter] array $params = [], int $default = 0): int
    {
        return $this->db->selectInt($sql, $params, $default);
    }

    /**
     * Returns the first column of the first row cast to string, or $default without a row; NULL stays null.
     *
     * @param array<int|string, mixed> $params
     */
    protected function selectString(string $sql, #[\SensitiveParameter] array $params = [], ?string $default = null): ?string
    {
        return $this->db->selectString($sql, $params, $default);
    }

    /**
     * Returns the first column of the first row cast to bool, or $default without a row; NULL gives false.
     *
     * @param array<int|string, mixed> $params
     */
    protected function selectBool(string $sql, #[\SensitiveParameter] array $params = [], bool $default = false): bool
    {
        return $this->db->selectBool($sql, $params, $default);
    }

    /**
     * Returns the first column of the first row cast to float, or $default without a row; NULL gives 0.0.
     *
     * @param array<int|string, mixed> $params
     */
    protected function selectFloat(string $sql, #[\SensitiveParameter] array $params = [], float $default = 0.0): float
    {
        return $this->db->selectFloat($sql, $params, $default);
    }

    /**
     * Returns the result of a SELECT count(*): $sql is run as given, not wrapped in a count.
     *
     * @param array<int|string, mixed> $params
     * @throws DatabaseException on query failure.
     */
    protected function selectCount(string $sql, #[\SensitiveParameter] array $params = []): int
    {
        return $this->db->count($sql, $params);
    }

    /**
     * Returns one page of rows, with LIMIT and OFFSET appended to $sql.
     *
     * @param array<int|string, mixed> $params
     * @return \stdClass[]
     */
    protected function selectPage(string $sql, int $page, int $perPage, #[\SensitiveParameter] array $params = []): array
    {
        return $this->db->selectPage($sql, $page, $perPage, $params);
    }

    /**
     * Same as selectPage(), with the page described by a PaginationRequest.
     *
     * @param array<int|string, mixed> $params
     * @return \stdClass[]
     */
    protected function selectPageWith(string $sql, PaginationRequest $pagination, #[\SensitiveParameter] array $params = []): array
    {
        return $this->db->selectPageWith($sql, $pagination, $params);
    }

    /**
     * Returns the rows of $sql with the ORDER BY of $sort appended.
     *
     * @param array<int|string, mixed> $params
     * @return \stdClass[]
     */
    protected function selectSorted(string $sql, SortRequest $sort, #[\SensitiveParameter] array $params = []): array
    {
        return $this->db->selectSorted($sql, $sort, $params);
    }

    /**
     * Returns the rows of $sql with the WHERE clause of $filter appended.
     *
     * @param array<string, string> $columnMap
     * @param array<int|string, mixed> $params
     * @return \stdClass[]
     */
    protected function selectFiltered(string $sql, FilterRequest $filter, array $columnMap, #[\SensitiveParameter] array $params = []): array
    {
        return $this->db->selectFiltered($sql, $filter, $columnMap, $params);
    }

    /**
     * Same as selectFiltered(), sorted by $sort.
     *
     * @param array<string, string> $columnMap
     * @param array<int|string, mixed> $params
     * @return \stdClass[]
     */
    protected function selectFilteredSorted(
        string $sql,
        FilterRequest $filter,
        array $columnMap,
        SortRequest $sort,
        #[\SensitiveParameter] array $params = [],
    ): array {
        return $this->db->selectFilteredSorted($sql, $filter, $columnMap, $sort, $params);
    }

    /**
     * Same as selectPageWith(), sorted by $sort.
     *
     * @param array<int|string, mixed> $params
     * @return \stdClass[]
     */
    protected function selectPageSorted(string $sql, SortRequest $sort, PaginationRequest $pagination, #[\SensitiveParameter] array $params = []): array
    {
        return $this->db->selectPageSorted($sql, $sort, $pagination, $params);
    }

    /**
     * Runs $countSql, then one page of $dataSql, both with $params, and returns the page with its totals.
     *
     * @param array<int|string, mixed> $params
     * @return array{items: \stdClass[], total: int, page: int, per_page: int, total_pages: int, has_previous: bool, has_next: bool}
     */
    protected function paginate(string $dataSql, string $countSql, int $page, int $perPage, #[\SensitiveParameter] array $params = []): array
    {
        return $this->db->paginate($dataSql, $countSql, $page, $perPage, $params);
    }

    /**
     * Same as paginate(), with the page described by a PaginationRequest.
     *
     * @param array<int|string, mixed> $params
     * @return array{items: \stdClass[], total: int, page: int, per_page: int, total_pages: int, has_previous: bool, has_next: bool}
     */
    protected function paginateWith(string $dataSql, string $countSql, PaginationRequest $pagination, #[\SensitiveParameter] array $params = []): array
    {
        return $this->db->paginateWith($dataSql, $countSql, $pagination, $params);
    }

    /**
     * Same as paginateWith(), with $dataSql sorted by $sort.
     *
     * @param array<int|string, mixed> $params
     * @return array{items: \stdClass[], total: int, page: int, per_page: int, total_pages: int, has_previous: bool, has_next: bool}
     */
    protected function paginateSortedWith(
        string $dataSql,
        string $countSql,
        SortRequest $sort,
        PaginationRequest $pagination,
        #[\SensitiveParameter] array $params = [],
    ): array {
        return $this->db->paginateSortedWith($dataSql, $countSql, $sort, $pagination, $params);
    }

    /**
     * Same as paginate(), returning a PaginatedResult.
     *
     * @param array<int|string, mixed> $params
     * @return PaginatedResult<\stdClass>
     */
    protected function paginateResult(string $dataSql, string $countSql, int $page, int $perPage, #[\SensitiveParameter] array $params = []): PaginatedResult
    {
        return $this->db->paginateResult($dataSql, $countSql, $page, $perPage, $params);
    }

    /**
     * Same as paginateResult(), with the page described by a PaginationRequest.
     *
     * @param array<int|string, mixed> $params
     * @return PaginatedResult<\stdClass>
     */
    protected function paginateResultWith(string $dataSql, string $countSql, PaginationRequest $pagination, #[\SensitiveParameter] array $params = []): PaginatedResult
    {
        return $this->db->paginateResultWith($dataSql, $countSql, $pagination, $params);
    }

    /**
     * Same as paginateResult(), mapping each item through $mapper.
     *
     * @param callable(\stdClass): mixed $mapper
     * @param array<int|string, mixed> $params
     * @return PaginatedResult<\stdClass>
     */
    protected function paginateResultMapped(
        string $dataSql,
        string $countSql,
        int $page,
        int $perPage,
        callable $mapper,
        #[\SensitiveParameter] array $params = [],
    ): PaginatedResult {
        return $this->db->paginateResultMapped($dataSql, $countSql, $page, $perPage, $mapper, $params);
    }

    /**
     * Same as paginateResultWith(), mapping each item through $mapper.
     *
     * @param callable(\stdClass): mixed $mapper
     * @param array<int|string, mixed> $params
     * @return PaginatedResult<\stdClass>
     */
    protected function paginateResultMappedWith(
        string $dataSql,
        string $countSql,
        PaginationRequest $pagination,
        callable $mapper,
        #[\SensitiveParameter] array $params = [],
    ): PaginatedResult {
        return $this->db->paginateResultMappedWith($dataSql, $countSql, $pagination, $mapper, $params);
    }

    /**
     * Same as paginateResultWith(), reading the page from an untrusted query array and capping its size at $maxPerPage.
     *
     * @param array<string, mixed> $query
     * @param array<int|string, mixed> $params
     * @return PaginatedResult<\stdClass>
     */
    protected function paginateResultFromQuery(
        string $dataSql,
        string $countSql,
        array $query,
        int $defaultPerPage = 25,
        int $maxPerPage = 100,
        #[\SensitiveParameter] array $params = [],
    ): PaginatedResult {
        return $this->db->paginateResultFromQuery(
            $dataSql,
            $countSql,
            $query,
            $defaultPerPage,
            $maxPerPage,
            $params,
        );
    }

    /**
     * Same as paginateResultWith(), with $dataSql sorted by $sort.
     *
     * @param array<int|string, mixed> $params
     * @return PaginatedResult<\stdClass>
     */
    protected function paginateSortedResultWith(
        string $dataSql,
        string $countSql,
        SortRequest $sort,
        PaginationRequest $pagination,
        #[\SensitiveParameter] array $params = [],
    ): PaginatedResult {
        return $this->db->paginateSortedResultWith($dataSql, $countSql, $sort, $pagination, $params);
    }

    /**
     * Same as paginateSortedResultWith(), with both queries filtered by $filter.
     *
     * @param array<string, string> $columnMap
     * @param array<int|string, mixed> $params
     * @return PaginatedResult<\stdClass>
     */
    protected function paginateFilteredSortedResultWith(
        string $dataSql,
        string $countSql,
        FilterRequest $filter,
        array $columnMap,
        SortRequest $sort,
        PaginationRequest $pagination,
        #[\SensitiveParameter] array $params = [],
    ): PaginatedResult {
        return $this->db->paginateFilteredSortedResultWith(
            $dataSql,
            $countSql,
            $filter,
            $columnMap,
            $sort,
            $pagination,
            $params,
        );
    }

    /**
     * Executes a statement and returns the affected row count.
     *
     * @param array<int|string, mixed> $params
     * @throws DatabaseException on query failure.
     */
    protected function execute(string $sql, #[\SensitiveParameter] array $params = []): int
    {
        return $this->db->execute($sql, $params);
    }

    /**
     * Same as execute(), named for an INSERT.
     *
     * @param array<int|string, mixed> $params
     */
    protected function insertRow(string $sql, #[\SensitiveParameter] array $params = []): int
    {
        return $this->db->insert($sql, $params);
    }

    /**
     * Executes an INSERT ... RETURNING id and returns that id, or false when there is none (ON CONFLICT DO NOTHING).
     *
     * @param array<int|string, mixed> $params
     * @throws DatabaseException on query failure, or when RETURNING is missing or wrong, as in Database::insertGetId().
     */
    protected function insertRowGetId(string $sql, #[\SensitiveParameter] array $params = []): string|false
    {
        return $this->db->insertGetId($sql, $params);
    }

    /**
     * Same as execute(), named for an UPDATE.
     *
     * @param array<int|string, mixed> $params
     */
    protected function updateRows(string $sql, #[\SensitiveParameter] array $params = []): int
    {
        return $this->db->update($sql, $params);
    }

    /**
     * Same as execute(), named for a DELETE.
     *
     * @param array<int|string, mixed> $params
     */
    protected function deleteRows(string $sql, #[\SensitiveParameter] array $params = []): int
    {
        return $this->db->delete($sql, $params);
    }

    /**
     * Returns whether the first column of the first row is truthy, false without a row.
     *
     * @param array<int|string, mixed> $params
     */
    protected function exists(string $sql, #[\SensitiveParameter] array $params = []): bool
    {
        return $this->db->exists($sql, $params);
    }

    /**
     * Returns the last generated id; refused on PostgreSQL, where insertRowGetId() with RETURNING replaces it.
     *
     * @throws DatabaseException on PostgreSQL, or when the driver cannot report the id.
     */
    protected function lastInsertId(): string|false
    {
        return $this->db->lastInsertId();
    }

    /**
     * Runs $work in a transaction, or in a savepoint when one is open, as Database::transaction() does.
     *
     * @template T
     * @param callable(Database): T $work
     * @return T
     * @throws DatabaseException when a step of the transaction fails, or with SQLSTATE 25P02 when $work caught the
     *         failure of a query() that left PostgreSQL unable to commit.
     * @throws \Throwable whatever $work throws.
     */
    protected function transaction(callable $work): mixed
    {
        return $this->db->transaction($work);
    }
}
