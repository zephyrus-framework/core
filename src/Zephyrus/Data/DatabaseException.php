<?php

declare(strict_types=1);

namespace Zephyrus\Data;

use PDOException;
use Zephyrus\Core\Config\DatabaseConfig;
use Zephyrus\Exceptions\ZephyrusRuntimeException;

/**
 * Raised when a database operation fails, or when the data layer refuses a misuse.
 *
 * A driver error can echo row values, so the message of a failed statement or transaction leaves its text out.
 * connectionFailed() names the server and the driver's reason, credentials masked: log it, never display it.
 * queryFailed() prints what its caller passes.
 */
final class DatabaseException extends ZephyrusRuntimeException
{
    private ?string $sql = null;
    private ?string $driverMessage = null;
    private ?string $sqlState = null;

    private const SQLSTATE_PATTERN = '/\A[0-9A-Z]{5}\z/';

    private const ROLLBACK_HINT = 'Inside a transaction, let this exception propagate so the row is rolled back.';

    /** Masks the credentials in the DSN and in the reason. */
    public static function connectionFailed(
        #[\SensitiveParameter] string $dsn,
        #[\SensitiveParameter] string $reason,
        ?\Throwable $previous = null,
    ): self {
        return new self(
            sprintf(
                'Database connection failed for DSN [%s]: %s',
                DatabaseConfig::withoutCredentials($dsn),
                DatabaseConfig::messageWithoutCredentials($reason),
            ),
            previous: $previous,
        );
    }

    /** A $pdoFactory returned a persistent connection that fromConfig() did not request. */
    public static function unrequestedPersistentConnection(): self
    {
        return new self(
            'The PDO factory given to Database::fromConfig() returned a persistent connection it was not asked for, '
            . 'whose session would carry over from an earlier request: remove PDO::ATTR_PERSISTENT from the factory '
            . 'and set database.persistent: true in the configuration to reuse connections.',
        );
    }

    /** A persistent PDO was passed to the Database constructor. */
    public static function persistentPdoInjected(): self
    {
        return new self(
            'Database refuses a persistent PDO, whose session would carry over from an earlier request: remove '
            . 'PDO::ATTR_PERSISTENT from the PDO and set database.persistent: true in the configuration, so '
            . 'Database::fromConfig() resets the session each time it reuses the connection.',
        );
    }

    /** The session of a reused persistent connection could not be reset, on the retry either. */
    public static function sessionResetFailed(#[\SensitiveParameter] PDOException $previous): self
    {
        $sqlState = self::extractSqlState($previous);

        return self::fromDriverError(
            "Persistent connection reset failed after one retry [SQLSTATE {$sqlState}]: driver detail withheld, "
            . 'read driverMessage() to inspect it',
            $sqlState,
            $previous,
        );
    }

    public static function queryFailed(string $sql, string $reason, ?\Throwable $previous = null): self
    {
        return new self("Query failed [{$sql}]: {$reason}", previous: $previous);
    }

    public static function lastInsertIdRefused(): self
    {
        return new self(
            'lastInsertId() is refused on PostgreSQL: use insertGetId() (insertRowGetId() in a Broker) with INSERT ... RETURNING id.',
        );
    }

    public static function returningYieldedNoColumn(): self
    {
        return new self(
            'The statement was executed, but it returned no column: RETURNING occurs only in a literal, comment or identifier. '
            . self::ROLLBACK_HINT,
        );
    }

    public static function returningNotSingleColumn(int $columns): self
    {
        return new self(
            "RETURNING must name exactly one column, found {$columns}. The statement was executed. " . self::ROLLBACK_HINT,
        );
    }

    public static function returningRequired(): self
    {
        return new self(
            'insertGetId() needs INSERT ... RETURNING id on PostgreSQL and SQLite: add RETURNING id to the statement.',
        );
    }

    /** Wraps a driver failure raised while executing $sql; the SQL and the driver text stay out of the message. */
    public static function queryExecutionFailed(string $sql, #[\SensitiveParameter] PDOException $previous): self
    {
        $sqlState = self::extractSqlState($previous);
        $exception = self::fromDriverError(
            "Query failed [SQLSTATE {$sqlState}]: statement and driver detail withheld, "
            . 'read sql() and driverMessage() to inspect them',
            $sqlState,
            $previous,
        );
        $exception->sql = $sql;

        return $exception;
    }

    /** Wraps a driver failure at a transaction stage (begin, commit, savepoint, release savepoint). */
    public static function transactionExecutionFailed(string $stage, #[\SensitiveParameter] PDOException $previous): self
    {
        $sqlState = self::extractSqlState($previous);

        return self::fromDriverError(
            "Transaction failed at {$stage} [SQLSTATE {$sqlState}]: driver detail withheld, "
            . 'read driverMessage() to inspect it',
            $sqlState,
            $previous,
        );
    }

    /** Maps a failed probe to transactionAborted() on SQLSTATE 25P02, else to transactionExecutionFailed(). */
    public static function transactionProbeFailed(string $stage, #[\SensitiveParameter] PDOException $previous): self
    {
        return self::extractSqlState($previous) === '25P02'
            ? self::transactionAborted($stage)
            : self::transactionExecutionFailed($stage, $previous);
    }

    /** A statement failed inside a transaction level whose exception was caught, so the level was rolled back. */
    public static function transactionAborted(string $stage): self
    {
        $exception = new self(
            "Transaction failed at {$stage} [SQLSTATE 25P02]: a statement inside it failed and its exception "
            . 'was caught, so its writes were rolled back; let the exception propagate, or catch it around '
            . 'a nested transaction()',
        );
        $exception->sqlState = '25P02';

        return $exception;
    }

    /**
     * Returns the SQLSTATE of a failed statement, transaction or session reset, null for any other failure.
     * PDO reports a connection lost mid-session as HY000, not 08006.
     */
    public function sqlState(): ?string
    {
        return $this->sqlState;
    }

    /** Returns the failed statement, null for any other failure; it shows the values its caller wrote into the SQL. */
    public function sql(): ?string
    {
        return $this->sql;
    }

    /** Returns the driver's error text, which can hold row values: scrub it before it reaches a log or a page. */
    public function driverMessage(): ?string
    {
        return $this->driverMessage;
    }

    /** The PDOException is not chained: handlers that walk the chain would print the driver text. */
    private static function fromDriverError(string $message, string $sqlState, #[\SensitiveParameter] PDOException $previous): self
    {
        $exception = new self($message);
        $exception->driverMessage = $previous->getMessage();
        $exception->sqlState = $sqlState;

        return $exception;
    }

    private static function extractSqlState(#[\SensitiveParameter] PDOException $e): string
    {
        $fromErrorInfo = $e->errorInfo[0] ?? null;
        if (is_string($fromErrorInfo) && preg_match(self::SQLSTATE_PATTERN, $fromErrorInfo) === 1) {
            return $fromErrorInfo;
        }

        $code = (string) $e->getCode();

        return preg_match(self::SQLSTATE_PATTERN, $code) === 1 ? $code : 'HY000';
    }
}
