<?php

declare(strict_types=1);

namespace Zephyrus\Data;

use PDO;
use PDOException;
use PDOStatement;
use Zephyrus\Core\Config\DatabaseConfig;

/**
 * Thin PDO wrapper that turns driver failures into DatabaseException.
 *
 * SQL text is sent as given: a request value goes in $params, a request column through SortRequest or FilterRequest.
 */
final class Database
{
    /** @var array<string, callable(string): mixed> */
    private array $typeConversions = [];

    /** @var array<string, array<string, callable(string): mixed>> */
    private array $columnTypeCache = [];

    /**
     * Shapes, never converters: a converter registered on one instance must not serve another.
     *
     * @var array<string, array{count: int, types: array<string, string>}>
     */
    private static array $sharedColumnMetadata = [];

    private static bool $sharedColumnMetadataEnabled = true;

    /** Null for an injected PDO: its database is unknown, so it shares no column shape. */
    private ?string $connectionDsn = null;

    private string $columnCacheVersion = '';

    private int $savepointDepth = 0;

    /**
     * Levels where a query() failed, checked before a commit that PostgreSQL would turn into a silent ROLLBACK.
     *
     * @var array<int, true>
     */
    private array $failedLevels = [];

    /**
     * Handles still alive in this process: fromConfig() must not reset a session under its holder.
     *
     * @var \WeakMap<PDO, array{string, string}>|null
     */
    private static ?\WeakMap $heldPersistentHandles = null;

    /** Completed by the process id: neither a handle opened elsewhere nor a parent process's may be reused. */
    private const PERSISTENT_POOL_PREFIX = 'zephyrus:';

    private const SESSION_RESET_ATTEMPTS = 2;

    private const MAX_SHARED_COLUMN_SHAPES = 2048;

    /** The version segment leaves the entries of an older layout unread. */
    private const APCU_KEY_PREFIX = 'zephyrus:column-shape:v1:';

    /** In seconds: bounds how long a column that changed type keeps its old converter. */
    private const APCU_TTL = 3600;

    private const RETURNING_PATTERN = '/\bRETURNING\b/i';

    private const BUILTIN_TYPE_CONVERSIONS = [
        'INT2' => 'intval',
        'INT4' => 'intval',
        'INT8' => 'intval',
        'LONG' => 'intval',
        'LONGLONG' => 'intval',
        'FLOAT4' => 'floatval',
        'FLOAT8' => 'floatval',
        'NUMERIC' => 'floatval',
        'DECIMAL' => 'floatval',
        'NEWDECIMAL' => 'floatval',
        'BOOL' => 'boolval',
    ];

    /**
     * @throws DatabaseException when the PDO is persistent and was not opened by fromConfig().
     */
    public function __construct(private readonly PDO $pdo)
    {
        if ($this->pdo->getAttribute(PDO::ATTR_PERSISTENT) && !isset(self::heldPersistentHandles()[$this->pdo])) {
            throw DatabaseException::persistentPdoInjected();
        }

        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_OBJ);

        // Forced off: an injected PDO may emulate prepares, and a driver without the attribute (SQLite) answers false.
        $this->pdo->setAttribute(PDO::ATTR_EMULATE_PREPARES, false);

        $this->registerBuiltinTypeConversions();
    }

    /**
     * Registers the converter of a PostgreSQL column type, in place of the built-in one if any.
     * It applies to rows, never to selectValue() and the methods built on it.
     *
     * @param string $typeName Type name in any case, such as 'JSONB'.
     * @param callable(string): mixed $converter Called only for a value PDO returns as a string.
     */
    public function registerTypeConversion(string $typeName, callable $converter): void
    {
        $this->typeConversions[strtoupper($typeName)] = $converter;

        $this->columnTypeCache = [];
    }

    /** Turns the process-wide column shape cache on, as it is by default, or off, which also flushes it. */
    public static function setSharedColumnMetadataEnabled(bool $enabled): void
    {
        self::$sharedColumnMetadataEnabled = $enabled;

        if (!$enabled) {
            self::flushSharedColumnMetadata();
        }
    }

    /**
     * Drops the column shapes shared through this process and APCu; an open Database keeps the types it resolved.
     * APCu memory belongs to one web SAPI: call this from a web request to reach its workers, not from the CLI.
     */
    public static function flushSharedColumnMetadata(): void
    {
        self::$sharedColumnMetadata = [];

        if (!self::apcuUsable() || !class_exists('APCUIterator')) {
            return;
        }

        // Not apcu_clear_cache(), which would drop the host application's own entries.
        apcu_delete(new \APCUIterator('/^' . preg_quote(self::APCU_KEY_PREFIX, '/') . '/'));
    }

    /**
     * Opens the PostgreSQL connection $config describes; a persistent one has its session reset first.
     * $pdoFactory must set no session state, SET ROLE included: the reset of a persistent connection erases it.
     *
     * @param null|callable(string, string, string, array<int, mixed>): PDO $pdoFactory
     *        Receives ($dsn, $username, $password, $options) and must honour the ATTR_PERSISTENT option.
     * @throws DatabaseException when the connection fails, the factory returns a persistent one that was not requested,
     *         or a persistent session cannot be reset, even on a second connection.
     */
    public static function fromConfig(#[\SensitiveParameter] DatabaseConfig $config, ?callable $pdoFactory = null): self
    {
        // DatabaseConfig refuses quotes and backslashes in these values, so quoting needs no escaping.
        $dsn = sprintf(
            "pgsql:host='%s';port=%d;dbname='%s'",
            $config->host,
            $config->port,
            $config->database,
        );

        // Unset, libpq's own default ('prefer') accepts a server without TLS.
        if ($config->sslMode !== null) {
            $dsn .= ';sslmode=' . $config->sslMode;
        }

        if ($config->sslRootCert !== null) {
            $dsn .= ";sslrootcert='" . $config->sslRootCert . "'";
        }

        $factory = $pdoFactory ?? static fn (string $dsn, string $username, #[\SensitiveParameter] string $password, array $options): PDO
            => PDO::connect($dsn, $username, $password, $options);

        $pdo = self::acquire($factory, $dsn, $config);

        $db = new self($pdo);

        $db->connectionDsn = $dsn;
        $db->columnCacheVersion = $config->columnCacheVersion;

        // DatabaseConfig accepts only letters, digits and underscores in a charset.
        try {
            $db->query(sprintf("SET client_encoding TO '%s'", $config->charset));
        } catch (DatabaseException) {
            // A charset the server lacks still yields a working connection.
        }

        return $db;
    }

    /**
     * @param callable(string, string, string, array<int, mixed>): PDO $factory
     * @throws DatabaseException
     */
    private static function acquire(
        callable $factory,
        #[\SensitiveParameter] string $dsn,
        #[\SensitiveParameter] DatabaseConfig $config,
    ): PDO {
        $identity = [$dsn, $config->username];
        $persistent = $config->persistent
            && !in_array($identity, iterator_to_array(self::heldPersistentHandles(), false), true);

        $options = [
            PDO::ATTR_PERSISTENT => $persistent ? self::PERSISTENT_POOL_PREFIX . getmypid() : false,

            // Not configurable: client-side emulation is a security downgrade.
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ];

        $attempts = 0;

        do {
            $attempts++;
            $pdo = self::connect($factory, $dsn, $config, $options);

            if (!$pdo->getAttribute(PDO::ATTR_PERSISTENT)) {
                return $pdo;
            }

            if (!$persistent) {
                throw DatabaseException::unrequestedPersistentConnection();
            }

            self::pinSharedHandleAttributes($pdo);

            // Not in a helper taking $pdo: the failure's trace arguments would keep the handle alive.
            try {
                // Two statements: DISCARD ALL cannot run inside the implicit block of a multi-statement string.
                if ($pdo->inTransaction()) {
                    $pdo->exec('ROLLBACK');
                }
                $pdo->exec('DISCARD ALL');

                // DISCARD ALL stops listening, but libpq keeps the notifications it already received.
                if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql') {
                    do {
                        // Explicit: getNotify() refuses the FETCH_OBJ default the constructor sets.
                        $notification = $pdo instanceof \Pdo\Pgsql
                            ? $pdo->getNotify(PDO::FETCH_ASSOC)
                            : $pdo->pgsqlGetNotify(PDO::FETCH_ASSOC);
                    } while ($notification !== false);
                }

                self::heldPersistentHandles()[$pdo] = $identity;

                return $pdo;
            } catch (PDOException $failure) {
                self::terminateBackend($pdo);

                // Released before the retry, or the pool would hand this same handle back.
                $pdo = null;
            }
        } while ($attempts < self::SESSION_RESET_ATTEMPTS);

        throw DatabaseException::sessionResetFailed($failure);
    }

    /** Ends the backend, so a session that could not be reset never returns to the pool. */
    private static function terminateBackend(PDO $pdo): void
    {
        try {
            $pdo->exec('SELECT pg_terminate_backend(pg_backend_pid())');
        } catch (PDOException) {
            // Expected: the statement ends its own backend.
        }
    }

    /**
     * @param callable(string, string, string, array<int, mixed>): PDO $factory
     * @param array<int, mixed> $options
     * @throws DatabaseException when the factory fails.
     */
    private static function connect(
        callable $factory,
        #[\SensitiveParameter] string $dsn,
        #[\SensitiveParameter] DatabaseConfig $config,
        array $options,
    ): PDO {
        try {
            $pdo = $factory($dsn, $config->username, $config->password, $options);

            // Set after connecting: the key collides with other drivers' options. Values stay bound by the server.
            if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql') {
                $pdo->setAttribute(\Pdo\Pgsql::ATTR_DISABLE_PREPARES, true);
            }
        } catch (\Throwable $e) {
            throw DatabaseException::connectionFailed($dsn, $e->getMessage());
        }

        return $pdo;
    }

    /** Pins the attributes a pooled handle keeps across requests: DISCARD ALL does not reach them. */
    private static function pinSharedHandleAttributes(PDO $pdo): void
    {
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_CASE, PDO::CASE_NATURAL);
        $pdo->setAttribute(PDO::ATTR_ORACLE_NULLS, PDO::NULL_NATURAL);
        $pdo->setAttribute(PDO::ATTR_STRINGIFY_FETCHES, false);
    }

    /**
     * @return \WeakMap<PDO, array{string, string}>
     */
    private static function heldPersistentHandles(): \WeakMap
    {
        return self::$heldPersistentHandles ??= new \WeakMap();
    }

    /**
     * Executes $sql with every value bound by its type (bool as 0 or 1), never written into it.
     *
     * @param array<int|string, mixed> $params A list for ? placeholders or names for named ones, never both.
     * @throws DatabaseException when the statement fails.
     * @throws \InvalidArgumentException when $sql or a text value holds a NUL byte, or a key or value cannot be bound.
     */
    public function query(string $sql, #[\SensitiveParameter] array $params = []): PDOStatement
    {
        if (str_contains($sql, "\0")) {
            throw new \InvalidArgumentException(
                'SQL text cannot hold a NUL byte: bind the value as a parameter instead of concatenating it into the statement.',
            );
        }

        $bindings = self::bindings($params);

        try {
            $stmt = $this->pdo->prepare($sql);

            foreach ($bindings as [$placeholder, $value, $type]) {
                $stmt->bindValue($placeholder, $value, $type);
            }

            $stmt->execute();

            return $stmt;
        } catch (PDOException $e) {
            $this->markFailedLevel();

            throw DatabaseException::queryExecutionFailed($sql, $e);
        }
    }

    /**
     * Returns every row, decoded by PostgreSQL column type; the elements of an array column stay strings, or null.
     *
     * @param array<int|string, mixed> $params
     * @return \stdClass[]
     */
    public function select(string $sql, #[\SensitiveParameter] array $params = []): array
    {
        $stmt = $this->query($sql, $params);
        $rows = $stmt->fetchAll();

        if ($this->typeConversions !== []) {
            $columnTypes = $this->resolveColumnTypes($sql, $stmt);
            foreach ($rows as $row) {
                $this->applyTypeConversions($row, $columnTypes);
            }
        }

        return $rows;
    }

    /**
     * Returns the first row, decoded as select() does, or null when no row matches.
     *
     * @param array<int|string, mixed> $params
     */
    public function selectOne(string $sql, #[\SensitiveParameter] array $params = []): ?\stdClass
    {
        $stmt = $this->query($sql, $params);
        $row = $stmt->fetch();

        if ($row === false) {
            return null;
        }

        if ($this->typeConversions !== []) {
            $columnTypes = $this->resolveColumnTypes($sql, $stmt);
            $this->applyTypeConversions($row, $columnTypes);
        }

        return $row;
    }

    /**
     * Returns the first column of the first row as PDO gives it, with no type conversion, or $default without a row.
     *
     * @param array<int|string, mixed> $params
     */
    public function selectValue(string $sql, #[\SensitiveParameter] array $params = [], mixed $default = null): mixed
    {
        // fetchColumn() answers false both for "no row" and for a false column.
        $row = $this->query($sql, $params)->fetch(PDO::FETCH_NUM);

        return $row === false ? $default : $row[0];
    }

    /**
     * Returns the first column of the first row cast to int, or $default without a row; NULL gives 0.
     *
     * @param array<int|string, mixed> $params
     */
    public function selectInt(string $sql, #[\SensitiveParameter] array $params = [], int $default = 0): int
    {
        return (int) $this->selectValue($sql, $params, $default);
    }

    /**
     * Returns the first column of the first row cast to string, or $default without a row; NULL stays null.
     *
     * @param array<int|string, mixed> $params
     */
    public function selectString(string $sql, #[\SensitiveParameter] array $params = [], ?string $default = null): ?string
    {
        $value = $this->selectValue($sql, $params, $default);

        return $value === null ? null : (string) $value;
    }

    /**
     * Returns the first column of the first row cast to bool, or $default without a row; NULL gives false.
     *
     * @param array<int|string, mixed> $params
     */
    public function selectBool(string $sql, #[\SensitiveParameter] array $params = [], bool $default = false): bool
    {
        return (bool) $this->selectValue($sql, $params, $default);
    }

    /**
     * Returns the first column of the first row cast to float, or $default without a row; NULL gives 0.0.
     *
     * @param array<int|string, mixed> $params
     */
    public function selectFloat(string $sql, #[\SensitiveParameter] array $params = [], float $default = 0.0): float
    {
        return (float) $this->selectValue($sql, $params, $default);
    }

    /**
     * Returns the result of a SELECT count(*): $sql is run as given, not wrapped in a count.
     *
     * @param array<int|string, mixed> $params
     */
    public function count(string $sql, #[\SensitiveParameter] array $params = []): int
    {
        return $this->selectInt($sql, $params, 0);
    }

    /**
     * Returns one page of rows, with LIMIT and OFFSET appended to $sql.
     *
     * @param array<int|string, mixed> $params
     * @return \stdClass[]
     */
    public function selectPage(string $sql, int $page, int $perPage, #[\SensitiveParameter] array $params = []): array
    {
        return $this->selectPageWith($sql, new PaginationRequest($page, $perPage), $params);
    }

    /**
     * Same as selectPage(), with the page described by a PaginationRequest.
     *
     * @param array<int|string, mixed> $params
     * @return \stdClass[]
     */
    public function selectPageWith(string $sql, PaginationRequest $pagination, #[\SensitiveParameter] array $params = []): array
    {
        return $this->select(
            $sql . sprintf(' LIMIT %d OFFSET %d', $pagination->limit(), $pagination->offset()),
            $params,
        );
    }

    /**
     * Returns the rows of $sql with the ORDER BY of $sort appended.
     *
     * @param array<int|string, mixed> $params
     * @return \stdClass[]
     */
    public function selectSorted(string $sql, SortRequest $sort, #[\SensitiveParameter] array $params = []): array
    {
        return $this->select($sql . $sort->toSql(), $params);
    }

    /**
     * Returns the rows of $sql with the WHERE clause of $filter appended.
     *
     * @param array<string, string> $columnMap
     * @param array<int|string, mixed> $params
     * @return \stdClass[]
     */
    public function selectFiltered(string $sql, FilterRequest $filter, array $columnMap, #[\SensitiveParameter] array $params = []): array
    {
        $where = $filter->toWhereClause($columnMap);

        return $this->select(
            $sql . $where['sql'],
            array_merge($params, $where['params']),
        );
    }

    /**
     * Same as selectFiltered(), sorted by $sort.
     *
     * @param array<string, string> $columnMap
     * @param array<int|string, mixed> $params
     * @return \stdClass[]
     */
    public function selectFilteredSorted(
        string $sql,
        FilterRequest $filter,
        array $columnMap,
        SortRequest $sort,
        #[\SensitiveParameter] array $params = [],
    ): array {
        $where = $filter->toWhereClause($columnMap);

        return $this->select(
            $sql . $where['sql'] . $sort->toSql(),
            array_merge($params, $where['params']),
        );
    }

    /**
     * Same as selectPageWith(), sorted by $sort.
     *
     * @param array<int|string, mixed> $params
     * @return \stdClass[]
     */
    public function selectPageSorted(string $sql, SortRequest $sort, PaginationRequest $pagination, #[\SensitiveParameter] array $params = []): array
    {
        return $this->selectPageWith($sql . $sort->toSql(), $pagination, $params);
    }

    /**
     * Runs $countSql, then one page of $dataSql, both with $params, and returns the page with its totals.
     *
     * @param array<int|string, mixed> $params
     * @return array{items: \stdClass[], total: int, page: int, per_page: int, total_pages: int, has_previous: bool, has_next: bool}
     */
    public function paginate(string $dataSql, string $countSql, int $page, int $perPage, #[\SensitiveParameter] array $params = []): array
    {
        return $this->paginateWith($dataSql, $countSql, new PaginationRequest($page, $perPage), $params);
    }

    /**
     * Same as paginate(), with the page described by a PaginationRequest.
     *
     * @param array<int|string, mixed> $params
     * @return array{items: \stdClass[], total: int, page: int, per_page: int, total_pages: int, has_previous: bool, has_next: bool}
     */
    public function paginateWith(string $dataSql, string $countSql, PaginationRequest $pagination, #[\SensitiveParameter] array $params = []): array
    {
        $total = $this->count($countSql, $params);
        $items = $this->selectPageWith($dataSql, $pagination, $params);
        $totalPages = max(1, (int) ceil($total / $pagination->perPage));

        return [
            'items' => $items,
            'total' => $total,
            'page' => $pagination->page,
            'per_page' => $pagination->perPage,
            'total_pages' => $totalPages,
            'has_previous' => $pagination->page > 1,
            'has_next' => $pagination->page < $totalPages,
        ];
    }

    /**
     * Same as paginateWith(), with $dataSql sorted by $sort.
     *
     * @param array<int|string, mixed> $params
     * @return array{items: \stdClass[], total: int, page: int, per_page: int, total_pages: int, has_previous: bool, has_next: bool}
     */
    public function paginateSortedWith(
        string $dataSql,
        string $countSql,
        SortRequest $sort,
        PaginationRequest $pagination,
        #[\SensitiveParameter] array $params = [],
    ): array {
        $total = $this->count($countSql, $params);
        $items = $this->selectPageSorted($dataSql, $sort, $pagination, $params);
        $totalPages = max(1, (int) ceil($total / $pagination->perPage));

        return [
            'items' => $items,
            'total' => $total,
            'page' => $pagination->page,
            'per_page' => $pagination->perPage,
            'total_pages' => $totalPages,
            'has_previous' => $pagination->page > 1,
            'has_next' => $pagination->page < $totalPages,
        ];
    }

    /**
     * Same as paginate(), returning a PaginatedResult.
     *
     * @param array<int|string, mixed> $params
     * @return PaginatedResult<\stdClass>
     */
    public function paginateResult(string $dataSql, string $countSql, int $page, int $perPage, #[\SensitiveParameter] array $params = []): PaginatedResult
    {
        return $this->paginateResultWith($dataSql, $countSql, new PaginationRequest($page, $perPage), $params);
    }

    /**
     * Same as paginateResult(), with the page described by a PaginationRequest.
     *
     * @param array<int|string, mixed> $params
     * @return PaginatedResult<\stdClass>
     */
    public function paginateResultWith(string $dataSql, string $countSql, PaginationRequest $pagination, #[\SensitiveParameter] array $params = []): PaginatedResult
    {
        return PaginatedResult::fromArray(
            $this->paginateWith($dataSql, $countSql, $pagination, $params),
        );
    }

    /**
     * Same as paginateResult(), mapping each item through $mapper.
     *
     * @param array<int|string, mixed> $params
     * @param callable(\stdClass): mixed $mapper
     * @return PaginatedResult<\stdClass>
     */
    public function paginateResultMapped(
        string $dataSql,
        string $countSql,
        int $page,
        int $perPage,
        callable $mapper,
        #[\SensitiveParameter] array $params = [],
    ): PaginatedResult {
        return $this->paginateResult($dataSql, $countSql, $page, $perPage, $params)
            ->mapItems($mapper);
    }

    /**
     * Same as paginateResultWith(), mapping each item through $mapper.
     *
     * @param array<int|string, mixed> $params
     * @param callable(\stdClass): mixed $mapper
     * @return PaginatedResult<\stdClass>
     */
    public function paginateResultMappedWith(
        string $dataSql,
        string $countSql,
        PaginationRequest $pagination,
        callable $mapper,
        #[\SensitiveParameter] array $params = [],
    ): PaginatedResult {
        return $this->paginateResultWith($dataSql, $countSql, $pagination, $params)
            ->mapItems($mapper);
    }

    /**
     * Same as paginateResultWith(), reading the page from an untrusted query array and capping its size at $maxPerPage.
     *
     * @param array<string, mixed> $query
     * @param array<int|string, mixed> $params
     * @return PaginatedResult<\stdClass>
     */
    public function paginateResultFromQuery(
        string $dataSql,
        string $countSql,
        array $query,
        int $defaultPerPage = 25,
        int $maxPerPage = 100,
        #[\SensitiveParameter] array $params = [],
    ): PaginatedResult {
        $pagination = PaginationRequest::fromQuery($query, $defaultPerPage, $maxPerPage);

        return $this->paginateResultWith($dataSql, $countSql, $pagination, $params);
    }

    /**
     * Same as paginateResultWith(), with $dataSql sorted by $sort.
     *
     * @param array<int|string, mixed> $params
     * @return PaginatedResult<\stdClass>
     */
    public function paginateSortedResultWith(
        string $dataSql,
        string $countSql,
        SortRequest $sort,
        PaginationRequest $pagination,
        #[\SensitiveParameter] array $params = [],
    ): PaginatedResult {
        return PaginatedResult::fromArray(
            $this->paginateSortedWith($dataSql, $countSql, $sort, $pagination, $params),
        );
    }

    /**
     * Same as paginateSortedResultWith(), with both queries filtered by $filter.
     *
     * @param array<string, string> $columnMap
     * @param array<int|string, mixed> $params
     * @return PaginatedResult<\stdClass>
     */
    public function paginateFilteredSortedResultWith(
        string $dataSql,
        string $countSql,
        FilterRequest $filter,
        array $columnMap,
        SortRequest $sort,
        PaginationRequest $pagination,
        #[\SensitiveParameter] array $params = [],
    ): PaginatedResult {
        $where = $filter->toWhereClause($columnMap);
        $bindings = array_merge($params, $where['params']);

        return $this->paginateSortedResultWith(
            $dataSql . $where['sql'],
            $countSql . $where['sql'],
            $sort,
            $pagination,
            $bindings,
        );
    }

    /**
     * Executes a statement and returns the affected row count.
     *
     * @param array<int|string, mixed> $params
     */
    public function execute(string $sql, #[\SensitiveParameter] array $params = []): int
    {
        return $this->query($sql, $params)->rowCount();
    }

    /**
     * Same as execute(), named for an INSERT.
     *
     * @param array<int|string, mixed> $params
     */
    public function insert(string $sql, #[\SensitiveParameter] array $params = []): int
    {
        return $this->execute($sql, $params);
    }

    /**
     * Executes an INSERT ... RETURNING id and returns that id, or false when there is none (ON CONFLICT DO NOTHING).
     * On a driver other than PostgreSQL and SQLite, a statement without RETURNING falls back to lastInsertId().
     *
     * @param array<int|string, mixed> $params
     * @throws DatabaseException when RETURNING is missing on PostgreSQL or SQLite, before the INSERT runs, or does not
     *         give exactly one column, after it ran: inside a transaction, let it propagate to undo the row.
     */
    public function insertGetId(string $sql, #[\SensitiveParameter] array $params = []): string|false
    {
        $requiresReturning = $this->requiresReturning();
        if ($requiresReturning && preg_match(self::RETURNING_PATTERN, $sql) !== 1) {
            throw DatabaseException::returningRequired();
        }

        $stmt = $this->query($sql, $params);
        if ($stmt->columnCount() === 0) {
            if ($requiresReturning) {
                throw DatabaseException::returningYieldedNoColumn();
            }

            return $this->lastInsertId();
        }

        if ($stmt->columnCount() !== 1) {
            throw DatabaseException::returningNotSingleColumn($stmt->columnCount());
        }

        $id = $stmt->fetchColumn();

        return $id === false || $id === null ? false : (string) $id;
    }

    /**
     * Same as execute(), named for an UPDATE.
     *
     * @param array<int|string, mixed> $params
     */
    public function update(string $sql, #[\SensitiveParameter] array $params = []): int
    {
        return $this->execute($sql, $params);
    }

    /**
     * Same as execute(), named for a DELETE.
     *
     * @param array<int|string, mixed> $params
     */
    public function delete(string $sql, #[\SensitiveParameter] array $params = []): int
    {
        return $this->execute($sql, $params);
    }

    /**
     * Returns whether the first column of the first row is truthy, false without a row.
     *
     * @param array<int|string, mixed> $params
     */
    public function exists(string $sql, #[\SensitiveParameter] array $params = []): bool
    {
        return $this->selectBool($sql, $params, false);
    }

    /**
     * Runs $work in a transaction: commits and returns its result, or rolls back and rethrows what it threw.
     * Inside an open transaction, $work runs in a savepoint, so its failure undoes only its own writes.
     *
     * @template T
     * @param callable(Database): T $work
     * @return T
     * @throws DatabaseException when a step of the transaction fails, or with SQLSTATE 25P02 when $work caught the
     *         failure of a query() that left PostgreSQL unable to commit.
     * @throws \Throwable whatever $work throws.
     */
    public function transaction(callable $work): mixed
    {
        if ($this->inTransaction()) {
            return $this->savepoint($work);
        }

        try {
            $this->pdo->beginTransaction();
        } catch (PDOException $e) {
            throw DatabaseException::transactionExecutionFailed('begin', $e);
        }

        $this->failedLevels = [];

        try {
            $result = $work($this);
        } catch (\Throwable $e) {
            $this->rollBackOpenTransaction();

            throw $e;
        }

        if ($this->failedSince(0) && ($probeFailure = $this->probeFailure('commit')) !== null) {
            $this->rollBackOpenTransaction();

            throw $probeFailure;
        }

        try {
            $this->pdo->commit();
        } catch (PDOException $e) {
            $this->rollBackOpenTransaction();

            throw DatabaseException::transactionExecutionFailed('commit', $e);
        }

        return $result;
    }

    /**
     * Returns the last generated id; refused on PostgreSQL, where it can name another table's sequence.
     * On SQLite it is stale after an insert that wrote no row.
     *
     * @throws DatabaseException on PostgreSQL, or when the driver cannot report the id.
     */
    public function lastInsertId(): string|false
    {
        if ($this->isPostgres()) {
            throw DatabaseException::lastInsertIdRefused();
        }

        try {
            return $this->pdo->lastInsertId();
        } catch (PDOException $e) {
            $this->markFailedLevel();

            throw DatabaseException::queryExecutionFailed('lastInsertId()', $e);
        }
    }

    private function isPostgres(): bool
    {
        return $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql';
    }

    private function requiresReturning(): bool
    {
        return in_array($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME), ['pgsql', 'sqlite'], true);
    }

    private function markFailedLevel(): void
    {
        if ($this->inTransaction()) {
            $this->failedLevels[$this->savepointDepth] = true;
        }
    }

    /**
     * Returns whether a transaction is open now; never cache it, since a transaction() callable may end its own.
     *
     * @phpstan-impure
     */
    public function inTransaction(): bool
    {
        return $this->pdo->inTransaction();
    }

    /**
     * Exposes the underlying PDO, for what the other methods do not cover.
     * transaction() does not track it: catch a failure there and PostgreSQL turns the COMMIT into a silent ROLLBACK.
     */
    public function pdo(): PDO
    {
        return $this->pdo;
    }

    /**
     * @param array<int|string, mixed> $params
     * @return list<array{int|string, mixed, int}>
     */
    private static function bindings(#[\SensitiveParameter] array $params): array
    {
        self::assertPositionalKeysAreZeroToN($params);

        $bindings = [];

        foreach ($params as $key => $value) {
            $placeholder = self::placeholder($key);
            $bindings[] = [$placeholder, ...self::bindable($placeholder, $value)];
        }

        return $bindings;
    }

    /**
     * @param array<int|string, mixed> $params
     */
    private static function assertPositionalKeysAreZeroToN(#[\SensitiveParameter] array $params): void
    {
        $keys = array_keys($params);
        $positional = array_filter($keys, static fn (int|string $key): bool => is_int($key));
        if ($positional === []) {
            return;
        }

        if (count($positional) !== count($keys)) {
            throw new \InvalidArgumentException('Query parameters cannot mix positional and named keys.');
        }

        $sorted = $keys;
        sort($sorted);
        if ($sorted !== range(0, count($keys) - 1)) {
            $listed = implode(', ', array_slice($keys, 0, 10));
            if (count($keys) > 10) {
                $listed .= ', ...';
            }

            throw new \InvalidArgumentException(sprintf(
                'Positional query parameters must use the keys 0 to n-1 (got keys %s): renumber them or use named parameters.',
                $listed,
            ));
        }
    }

    private static function placeholder(int|string $key): int|string
    {
        if ($key === '' || $key === PHP_INT_MAX || (is_int($key) && $key < 0)) {
            throw new \InvalidArgumentException(sprintf(
                'Query parameter key %s is not a placeholder: use a list for ? placeholders and names for named ones.',
                $key === '' ? "''" : $key,
            ));
        }

        // PDO numbers ? placeholders from 1, the list from 0.
        return is_int($key) ? $key + 1 : $key;
    }

    /**
     * @return array{mixed, int}
     */
    private static function bindable(int|string $placeholder, #[\SensitiveParameter] mixed $value): array
    {
        return match (true) {
            $value === null => [null, PDO::PARAM_NULL],
            // As 0/1 rather than PARAM_BOOL's 't'/'f', which a text column keeps and reads back as true.
            is_bool($value) => [(int) $value, PDO::PARAM_INT],
            is_int($value) => [$value, PDO::PARAM_INT],
            is_string($value) => [self::refuseNulByte($placeholder, $value), PDO::PARAM_STR],
            is_float($value) => [self::floatLiteral($value), PDO::PARAM_STR],
            $value instanceof Binary => [$value->bytes, PDO::PARAM_LOB],
            $value instanceof \DateTimeInterface => [$value->format('Y-m-d H:i:s.uP'), PDO::PARAM_STR],
            $value instanceof \BackedEnum => self::bindable($placeholder, $value->value),
            $value instanceof \Stringable => [self::refuseNulByte($placeholder, (string) $value), PDO::PARAM_STR],
            is_resource($value) && get_resource_type($value) === 'stream' => [$value, PDO::PARAM_LOB],
            default => throw new \InvalidArgumentException(sprintf(
                'Query parameter %s cannot be bound: %s has no SQL form. Bind a scalar, null, a '
                . 'DateTimeInterface, a BackedEnum, a Stringable, a Binary or a stream.',
                self::placeholderName($placeholder),
                get_debug_type($value),
            )),
        };
    }

    /** pdo_pgsql would cut the text short at the NUL byte. */
    private static function refuseNulByte(int|string $placeholder, #[\SensitiveParameter] string $value): string
    {
        if (str_contains($value, "\0")) {
            throw new \InvalidArgumentException(sprintf(
                'Query parameter %s cannot be bound: text cannot hold a NUL byte. '
                . 'Validate request input before querying; bind real binary data as a %s.',
                self::placeholderName($placeholder),
                Binary::class,
            ));
        }

        return $value;
    }

    private static function placeholderName(int|string $placeholder): string
    {
        return is_int($placeholder) ? '#' . $placeholder : ':' . ltrim($placeholder, ':');
    }

    /** The shortest text that reads back as the same double, whatever the precision and locale settings. */
    private static function floatLiteral(float $value): string
    {
        if (is_nan($value)) {
            return 'NaN';
        }

        if (is_infinite($value)) {
            return $value > 0 ? 'Infinity' : '-Infinity';
        }

        if ($value === 0.0) {
            return fdiv(1.0, $value) < 0 ? '-0' : '0';
        }

        // Below 2^53 an integral double is exact, and an integer column rejects "45.0".
        if ($value === floor($value) && abs($value) < 9007199254740992.0) {
            return sprintf('%.0F', $value);
        }

        for ($precision = 15; $precision < 17; $precision++) {
            $literal = sprintf("%.{$precision}h", $value);

            if ((float) $literal === $value) {
                return $literal;
            }
        }

        return sprintf('%.17h', $value);
    }

    /**
     * @template T
     * @param callable(Database): T $work
     * @return T
     */
    private function savepoint(callable $work): mixed
    {
        $name = 'zephyrus_tx_' . ($this->savepointDepth + 1);

        try {
            $this->pdo->exec("SAVEPOINT {$name}");
        } catch (PDOException $e) {
            throw DatabaseException::transactionExecutionFailed('savepoint', $e);
        }

        $depth = ++$this->savepointDepth;

        try {
            $result = $work($this);
        } catch (\Throwable $e) {
            $this->rollBackToSavepoint($name, $depth);

            throw $e;
        } finally {
            $this->savepointDepth--;
        }

        if ($this->failedSince($depth) && ($probeFailure = $this->probeFailure('release savepoint')) !== null) {
            $this->rollBackToSavepoint($name, $depth);

            throw $probeFailure;
        }

        try {
            $this->pdo->exec("RELEASE SAVEPOINT {$name}");
        } catch (PDOException $e) {
            $this->rollBackToSavepoint($name, $depth);

            throw DatabaseException::transactionExecutionFailed('release savepoint', $e);
        }

        return $result;
    }

    private function rollBackOpenTransaction(): void
    {
        $this->failedLevels = [];

        if (!$this->inTransaction()) {
            return;
        }

        try {
            $this->pdo->rollBack();
        } catch (PDOException) {
            // A failed rollback must not mask the exception that caused it.
        }
    }

    private function rollBackToSavepoint(string $name, int $depth): void
    {
        // One try on purpose: a release without the rollback would keep the writes.
        try {
            $this->pdo->exec("ROLLBACK TO SAVEPOINT {$name}");
            $this->pdo->exec("RELEASE SAVEPOINT {$name}");
        } catch (PDOException) {
            return;
        }

        $this->failedLevels = array_filter(
            $this->failedLevels,
            static fn (int $level): bool => $level < $depth,
            ARRAY_FILTER_USE_KEY,
        );
    }

    /** Asks the server: a recorded failure may have been undone by the savepoint $work set, and SQLite never aborts. */
    private function probeFailure(string $stage): ?DatabaseException
    {
        try {
            $this->pdo->query('SELECT 1');
        } catch (PDOException $e) {
            return DatabaseException::transactionProbeFailed($stage, $e);
        }

        return null;
    }

    private function failedSince(int $depth): bool
    {
        foreach ($this->failedLevels as $level => $_) {
            if ($level >= $depth) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<string, callable(string): mixed> column name => converter
     */
    private function resolveColumnTypes(string $sql, PDOStatement $stmt): array
    {
        // Part of both cache keys: a SELECT * that gains or loses a column misses.
        $columnCount = $stmt->columnCount();

        if (!self::shapeFollowsText($sql)) {
            return $this->convertersFor(self::describeColumns($stmt, $columnCount));
        }

        $localKey = $sql . '|' . $columnCount;

        if (isset($this->columnTypeCache[$localKey])) {
            return $this->columnTypeCache[$localKey];
        }

        $shared = $this->connectionDsn !== null && self::$sharedColumnMetadataEnabled;
        $sharedKey = $shared
            ? sha1(strlen($this->connectionDsn) . ':' . $this->connectionDsn . strlen($this->columnCacheVersion) . ':' . $this->columnCacheVersion . $sql) . '|' . $columnCount
            : '';
        $shape = null;

        if ($shared) {
            $shape = self::$sharedColumnMetadata[$sharedKey] ?? null;

            if ($shape !== null && $shape['count'] !== $columnCount) {
                $shape = null;
            }

            if ($shape === null) {
                $shape = self::fetchColumnShapeFromApcu($sharedKey, $columnCount);

                if ($shape !== null) {
                    self::rememberColumnShape($sharedKey, $shape);
                }
            }
        }

        if ($shape === null) {
            $shape = self::describeColumns($stmt, $columnCount);

            if ($shared) {
                self::rememberColumnShape($sharedKey, $shape);
                self::storeColumnShapeInApcu($sharedKey, $shape);
            }
        }

        return $this->columnTypeCache[$localKey] = $this->convertersFor($shape);
    }

    /**
     * @param array{count: int, types: array<string, string>} $shape
     * @return array<string, callable(string): mixed> column name => converter
     */
    private function convertersFor(array $shape): array
    {
        $map = [];

        foreach ($shape['types'] as $name => $nativeType) {
            if (isset($this->typeConversions[$nativeType])) {
                $map[$name] = $this->typeConversions[$nativeType];
            } elseif (str_starts_with($nativeType, '_')) {
                // PostgreSQL array types, such as _INT4.
                $map[$name] = PostgresArrayParser::parse(...);
            }
        }

        return $map;
    }

    /** A FETCH or an EXECUTE can return another shape under the same text, so only these statements are cached. */
    private static function shapeFollowsText(string $sql): bool
    {
        return preg_match(
            '~^(?:\s|--[^\r\n]*|/\*(?:[^*/]|\*(?!/)|/(?!\*))*+\*/)*+(?:\(|(?:select|with|values|table|insert|update|delete|merge)\b)~is',
            $sql,
        ) === 1;
    }

    /**
     * Records the columns without a converter too: another instance may have registered one for them.
     *
     * @return array{count: int, types: array<string, string>}
     */
    private static function describeColumns(PDOStatement $stmt, int $columnCount): array
    {
        $types = [];

        for ($i = 0; $i < $columnCount; $i++) {
            $meta = $stmt->getColumnMeta($i);
            if ($meta === false) {
                continue;
            }

            $types[$meta['name']] = strtoupper($meta['native_type'] ?? '');
        }

        return ['count' => $columnCount, 'types' => $types];
    }

    /**
     * @param array{count: int, types: array<string, string>} $shape
     */
    private static function rememberColumnShape(string $key, array $shape): void
    {
        if (count(self::$sharedColumnMetadata) >= self::MAX_SHARED_COLUMN_SHAPES) {
            self::$sharedColumnMetadata = [];
        }

        self::$sharedColumnMetadata[$key] = $shape;
    }

    /**
     * Returns null for any entry it cannot trust: a repeated description is safe, a skipped conversion is not.
     *
     * @return array{count: int, types: array<string, string>}|null
     */
    private static function fetchColumnShapeFromApcu(string $key, int $columnCount): ?array
    {
        if (!self::apcuUsable()) {
            return null;
        }

        $success = false;
        /** @var mixed $cached */
        $cached = apcu_fetch(self::APCU_KEY_PREFIX . $key, $success);

        if (!$success) {
            return null;
        }

        if (!is_array($cached)
            || !is_int($cached['count'] ?? null)
            || !is_array($cached['types'] ?? null)
            || $cached['count'] !== $columnCount
        ) {
            return null;
        }

        foreach ($cached['types'] as $nativeType) {
            if (!is_string($nativeType)) {
                return null;
            }
        }

        /** @var array{count: int, types: array<string, string>} $cached */
        return $cached;
    }

    /**
     * @param array{count: int, types: array<string, string>} $shape
     */
    private static function storeColumnShapeInApcu(string $key, array $shape): void
    {
        if (!self::apcuUsable()) {
            return;
        }

        apcu_store(self::APCU_KEY_PREFIX . $key, $shape, self::APCU_TTL);
    }

    private static function apcuUsable(): bool
    {
        return function_exists('apcu_fetch') && apcu_enabled();
    }

    /**
     * @param array<string, callable> $columnTypes column name => converter
     */
    private function applyTypeConversions(\stdClass $row, array $columnTypes): void
    {
        foreach ($columnTypes as $column => $converter) {
            if (isset($row->$column) && is_string($row->$column)) {
                $row->$column = $converter($row->$column);
            }
        }
    }

    private function registerBuiltinTypeConversions(): void
    {
        foreach (self::BUILTIN_TYPE_CONVERSIONS as $type => $fn) {
            $this->typeConversions[$type] = $fn;
        }

        $jsonDecoder = static fn (string $v): mixed => json_decode($v);
        $this->typeConversions['JSONB'] = $jsonDecoder;
        $this->typeConversions['JSON'] = $jsonDecoder;
    }
}
