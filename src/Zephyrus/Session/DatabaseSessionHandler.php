<?php

declare(strict_types=1);

namespace Zephyrus\Session;

use Closure;
use PDO;
use SensitiveParameterValue;
use Throwable;
use Zephyrus\Data\Database;
use Zephyrus\Data\DatabaseException;

/**
 * Session save handler that stores sessions in a database table, so servers can share them.
 *
 *   CREATE TABLE <table> (
 *       session_id VARCHAR PRIMARY KEY,
 *       access     INTEGER NOT NULL,
 *       expire     INTEGER NOT NULL,
 *       data       TEXT NOT NULL DEFAULT ''
 *   );
 *   CREATE INDEX <table>_access_idx ON <table> (access);
 *
 * Requires INSERT ... ON CONFLICT DO UPDATE (PostgreSQL 9.5+, SQLite 3.24+) on a primary or unique id column.
 * Columns this handler does not write stay NULL: give them a default or drop them.
 * Payloads that are not valid UTF-8, hold a NUL or start with "base64:" are stored base64-encoded: LIKE misses them.
 * A Closure database runs at most once: after it fails, every callback that needs the database throws, with what
 * it threw as previous.
 * A wrapper must forward create_sid(), validateId() and close(): without the first two PHP issues its own ids and
 * skips its strict-mode check, and close() releases a lock still held.
 */
final class DatabaseSessionHandler implements
    \SessionHandlerInterface,
    \SessionIdInterface,
    \SessionUpdateTimestampHandlerInterface
{
    /**
     * Accepts any session id PHP can generate, wider than what create_sid() issues.
     * Anchored with \A and \z, because $ also matches before a final newline.
     */
    public const DEFAULT_ID_PATTERN = '/\A[A-Za-z0-9,-]{22,256}\z/';

    /**
     * The classid of every advisory lock taken here ("ZEPH"), with the two-key form only.
     * In pg_locks: locktype = 'advisory' AND classid = 1514491976 AND objsubid = 2.
     */
    public const ADVISORY_LOCK_NAMESPACE = 0x5A455048;

    private const ISSUED_ID_DIGITS = '0123456789abcdef';

    private const MIXED_ISSUED_ID_SAMPLE = '0123456789abcdef0123456789abcdef';

    /** Bounded: an unbounded wait would block every later request of the session. */
    private const LOCK_WAIT_SECONDS = 5;

    private const LIVE_ROW = 'expire > ? AND access > ?';

    private const ENCODED_PAYLOAD_PREFIX = 'base64:';

    private const LOCK_SAVEPOINT = 'zephyrus_session_lock';

    private const STATE_RESUMED = 'resumed';

    private const STATE_CREATED = 'created';

    private const STATE_DESTROYED = 'destroyed';

    /** The stored payload is unknown, so nothing may replace it. */
    private const STATE_READ_FAILED = 'read_failed';

    /** Session ids and payloads are wrapped to keep them out of a dump of the handler. */
    private SensitiveParameterValue $idStates;

    private SensitiveParameterValue $storedData;

    private ?SensitiveParameterValue $lockedId = null;

    private bool $locking;

    private ?string $driver = null;

    private ?Database $resolved = null;

    private ?SessionException $unavailable = null;

    /**
     * Turns session.use_strict_mode on, unless the session is active or output has begun.
     *
     * @param Database|Closure(): Database $database
     * @param string $idPattern Must also accept the ids create_sid() returns.
     *
     * @throws SessionException when $idPattern is invalid, cannot be matched or refuses the ids create_sid() returns.
     */
    public function __construct(
        private readonly Database|Closure $database,
        private readonly string $table = 'public.session',
        private readonly string $idColumn = 'session_id',
        private readonly string $idPattern = self::DEFAULT_ID_PATTERN,
        bool $lockSessions = true,
    ) {
        $this->checkIdPattern();

        $this->idStates = new SensitiveParameterValue([]);
        $this->storedData = new SensitiveParameterValue([]);
        $this->locking = $lockSessions;
        self::forceStrictMode();
    }

    private function checkIdPattern(): void
    {
        $warning = null;
        set_error_handler(static function (int $severity, string $message) use (&$warning): bool {
            $prefix = 'preg_match(): ';
            $warning = str_starts_with($message, $prefix) ? substr($message, strlen($prefix)) : $message;

            return true;
        });

        try {
            foreach (self::issuedIdSamples() as $sample) {
                $matched = preg_match($this->idPattern, $sample);

                if ($matched === false) {
                    throw $warning !== null
                        ? SessionException::invalidIdPattern($this->idPattern, $warning)
                        : SessionException::idPatternMatchFailed($this->idPattern, preg_last_error_msg());
                }

                if ($matched === 0) {
                    throw SessionException::idPatternRefusesIssuedIds($this->idPattern);
                }
            }
        } finally {
            restore_error_handler();
        }
    }

    /**
     * @return list<string>
     */
    private static function issuedIdSamples(): array
    {
        $samples = array_map(
            static fn (string $digit): string => str_repeat($digit, 32),
            str_split(self::ISSUED_ID_DIGITS),
        );

        return [...$samples, self::MIXED_ISSUED_ID_SAMPLE];
    }

    /** PHP calls validateId() only under strict mode, and refuses session.* changes once active or after output. */
    private static function forceStrictMode(): void
    {
        if (ini_get('session.use_strict_mode') === '1') {
            return;
        }

        if (session_status() === PHP_SESSION_ACTIVE || headers_sent()) {
            return;
        }

        ini_set('session.use_strict_mode', '1');
    }

    private function database(): Database
    {
        if ($this->resolved !== null) {
            return $this->resolved;
        }

        if ($this->unavailable !== null) {
            throw $this->unavailable;
        }

        if ($this->database instanceof Database) {
            return $this->resolved = $this->database;
        }

        try {
            /** @var mixed $database */
            $database = ($this->database)();
        } catch (Throwable $failure) {
            throw $this->unavailable = SessionException::databaseUnavailable($this->table, $failure);
        }

        if (!$database instanceof Database) {
            throw $this->unavailable = SessionException::databaseNotReturned($this->table, get_debug_type($database));
        }

        return $this->resolved = $database;
    }

    public function open(string $path, string $name): bool
    {
        return true;
    }

    public function close(): bool
    {
        $this->releaseLock();

        return true;
    }

    /** Generates a session id of 32 lowercase hexadecimal characters (128 random bits). */
    public function create_sid(): string
    {
        return bin2hex(random_bytes(16));
    }

    /**
     * Accepts a client-supplied id only when it matches the pattern and has a live row.
     *
     * @throws SessionException when the database could not be resolved.
     */
    public function validateId(#[\SensitiveParameter] string $id): bool
    {
        if (!$this->isValidId($id)) {
            return false;
        }

        return $this->database()->selectOne(
            "SELECT {$this->idColumn} FROM {$this->table} WHERE {$this->idColumn} = ? AND " . self::LIVE_ROW,
            [$id, ...$this->liveParameters()],
        ) !== null;
    }

    /**
     * Refreshes an unchanged session with a bare UPDATE, so a row deleted meanwhile is not re-created.
     *
     * @throws SessionException when the database could not be resolved.
     * @throws DatabaseException when the statement fails.
     */
    public function updateTimestamp(#[\SensitiveParameter] string $id, #[\SensitiveParameter] string $data): bool
    {
        // Captured wrapped: a debug page renders the variables a closure captures.
        $maskedId = new SensitiveParameterValue($id);

        return $this->writeRow($id, $data === '', function () use ($maskedId): int {
            $access = time();

            return $this->database()->execute(
                "UPDATE {$this->table}
                    SET access = ?, expire = ?
                  WHERE {$this->idColumn} = ?",
                [$access, $access + $this->maxLifetime(), $maskedId->getValue()],
            );
        });
    }

    /**
     * Returns a live row's payload and '' otherwise; on PostgreSQL, with lockSessions, it also tries to lock it.
     *
     * @throws SessionException when the database could not be resolved or the data column is not text.
     * @throws DatabaseException when the SELECT fails.
     */
    public function read(#[\SensitiveParameter] string $id): string
    {
        if (!$this->isValidId($id)) {
            return '';
        }

        $this->acquireLock($id);

        $maskedId = new SensitiveParameterValue($id);
        $select = fn (): ?\stdClass => $this->database()->selectOne(
            "SELECT data FROM {$this->table} WHERE {$this->idColumn} = ? AND " . self::LIVE_ROW,
            [$maskedId->getValue(), ...$this->liveParameters()],
        );

        try {
            // Under a savepoint in the caller's transaction, so a failure leaves it able to run the unlock.
            $row = $this->database()->inTransaction() ? $this->database()->transaction($select) : $select();
            $stored = $row === null ? null : $this->storedText($row->data);
        } catch (Throwable $failure) {
            // PHP does not call close() when read() throws out of session_start().
            $this->setIdState($id, self::STATE_READ_FAILED);
            $this->releaseLock();

            throw $failure;
        }

        if ($stored === null) {
            // A new session keeps no lock, so requests admitted before a logout may race to recreate this id.
            $this->setIdState($id, self::STATE_CREATED);
            $this->releaseLock();

            return '';
        }

        $this->setIdState($id, self::STATE_RESUMED);
        $this->setStoredData($id, $stored);

        return self::decodePayload($stored);
    }

    /** @return array<string, self::STATE_*> */
    private function idStates(): array
    {
        return $this->idStates->getValue();
    }

    /** @param self::STATE_* $state */
    private function setIdState(#[\SensitiveParameter] string $id, string $state): void
    {
        $states = $this->idStates();
        $states[$id] = $state;
        $this->idStates = new SensitiveParameterValue($states);
    }

    /** @return array<string, string> */
    private function storedData(): array
    {
        return $this->storedData->getValue();
    }

    private function setStoredData(#[\SensitiveParameter] string $id, #[\SensitiveParameter] string $data): void
    {
        $stored = $this->storedData();
        $stored[$id] = $data;
        $this->storedData = new SensitiveParameterValue($stored);
    }

    private function lockedId(): ?string
    {
        return $this->lockedId?->getValue();
    }

    private function isValidId(#[\SensitiveParameter] string $id): bool
    {
        return preg_match($this->idPattern, $id) === 1;
    }

    /**
     * Updates a resumed session, refused when its row is gone or its data changed since this handler saw it (a legacy
     * raw NUL skips the data check), and upserts a non-empty new one.
     * A change to another column, or data back to the same bytes, does not refuse the write.
     *
     * @throws SessionException when the database could not be resolved.
     * @throws DatabaseException when the statement fails.
     */
    public function write(#[\SensitiveParameter] string $id, #[\SensitiveParameter] string $data): bool
    {
        $maskedId = new SensitiveParameterValue($id);
        $maskedData = new SensitiveParameterValue($data);

        return $this->writeRow($id, $data === '', function (bool $resumed) use ($maskedId, $maskedData): int {
            $id = $maskedId->getValue();
            $stored = self::encodePayload($maskedData->getValue());
            $access = time();
            $expire = $access + $this->maxLifetime();

            if ($resumed) {
                $previous = $this->storedData()[$id];
                // Only a row written before payload encoding can hold a raw NUL, which cannot be bound.
                $unbindable = str_contains($previous, "\0");
                $updated = $this->database()->execute(
                    "UPDATE {$this->table}
                        SET access = ?, expire = ?, data = ?
                      WHERE {$this->idColumn} = ?" . ($unbindable ? '' : ' AND data = ?'),
                    [$access, $expire, $stored, $id, ...($unbindable ? [] : [$previous])],
                );

                if ($updated > 0) {
                    $this->setStoredData($id, $stored);
                } else {
                    error_log('Zephyrus: session write refused, the session changed or was deleted since this request read it');
                }

                return $updated;
            }

            return $this->database()->execute(
                "INSERT INTO {$this->table} ({$this->idColumn}, access, expire, data)
                 VALUES (?, ?, ?, ?)
                 ON CONFLICT ({$this->idColumn}) DO UPDATE
                 SET access = EXCLUDED.access, expire = EXCLUDED.expire, data = EXCLUDED.data",
                [$id, $access, $expire, $stored],
            );
        });
    }

    private static function encodePayload(string $data): string
    {
        $verbatim = !str_contains($data, "\0")
            && mb_check_encoding($data, 'UTF-8')
            && !str_starts_with($data, self::ENCODED_PAYLOAD_PREFIX);

        return $verbatim ? $data : self::ENCODED_PAYLOAD_PREFIX . base64_encode($data);
    }

    private function storedText(mixed $data): string
    {
        if (!is_string($data)) {
            throw SessionException::dataColumnNotText($this->table, get_debug_type($data));
        }

        return $data;
    }

    private static function decodePayload(string $stored): string
    {
        if (!str_starts_with($stored, self::ENCODED_PAYLOAD_PREFIX)) {
            return $stored;
        }

        $encoded = substr($stored, strlen(self::ENCODED_PAYLOAD_PREFIX));
        $payload = base64_decode($encoded, true);

        // Only canonical base64 is decoded: a raw row written by an older version may start with the prefix.
        return $payload !== false && base64_encode($payload) === $encoded ? $payload : $stored;
    }

    /**
     * @param callable(bool): int $statement
     */
    private function writeRow(#[\SensitiveParameter] string $id, bool $nothingToStore, callable $statement): bool
    {
        if (!$this->isValidId($id)) {
            return false;
        }

        if ($this->unavailable !== null) {
            throw $this->unavailable;
        }

        $state = $this->idStates()[$id] ?? null;

        try {
            return match ($state) {
                null => self::refuseUnreadId(),
                // Writing would rebuild the row destroy() removed.
                self::STATE_DESTROYED => true,
                self::STATE_READ_FAILED => false,
                self::STATE_CREATED => $nothingToStore || $statement(false) > 0,
                self::STATE_RESUMED => $statement(true) > 0,
            };
        } finally {
            $this->releaseLock();
        }
    }

    private static function refuseUnreadId(): false
    {
        trigger_error(
            'DatabaseSessionHandler refused to write a session it never read, so nothing is stored. '
            . 'A handler wrapping it must delegate read() before write() or updateTimestamp().',
            E_USER_WARNING,
        );

        return false;
    }

    /**
     * Deletes the session row; true means none remains, so session_regenerate_id(true) can proceed.
     *
     * @throws SessionException when the database could not be resolved.
     * @throws DatabaseException when the statement fails.
     */
    public function destroy(#[\SensitiveParameter] string $id): bool
    {
        if (!$this->isValidId($id)) {
            // An invalid id cannot have been stored.
            return true;
        }

        try {
            $this->database()->execute(
                "DELETE FROM {$this->table} WHERE {$this->idColumn} = ?",
                [$id],
            );
            $this->setIdState($id, self::STATE_DESTROYED);
        } finally {
            if ($id === $this->lockedId()) {
                $this->releaseLock();
            }
        }

        return true;
    }

    /**
     * Deletes every row idle for longer than $max_lifetime and returns their number.
     *
     * @throws SessionException when the database could not be resolved.
     * @throws DatabaseException when the statement fails.
     */
    public function gc(int $max_lifetime): int|false
    {
        $threshold = time() - $max_lifetime;

        return $this->database()->execute(
            "DELETE FROM {$this->table} WHERE access < ?",
            [$threshold],
        );
    }

    /** @return array{int, int} */
    private function liveParameters(): array
    {
        $now = time();

        return [$now, $now - $this->maxLifetime()];
    }

    private function maxLifetime(): int
    {
        return (int) ini_get('session.gc_maxlifetime');
    }

    /** Session-level, so it outlives the application's transactions; taken here because open() gets no id. */
    private function acquireLock(#[\SensitiveParameter] string $id): void
    {
        if (!$this->locking || $this->lockedId() === $id || !$this->supportsAdvisoryLocks()) {
            return;
        }

        $this->releaseLock();

        // The release may have found the previous lock gone and turned locking off.
        if (!$this->locking) {
            return;
        }

        $key = [self::ADVISORY_LOCK_NAMESPACE, self::advisoryLockKey($id)];

        $granted = $this->bestEffort(
            fn (): bool => $this->database()->selectBool('SELECT pg_try_advisory_lock(?, ?)', $key),
        );

        if ($granted === true || ($granted === false && $this->waitForLock($key))) {
            $this->lockedId = new SensitiveParameterValue($id);
        }
    }

    /**
     * @param array{int, int} $key
     */
    private function waitForLock(array $key): bool
    {
        $database = $this->database();
        $nested = $database->inTransaction();

        try {
            if ($nested) {
                $database->query('SAVEPOINT ' . self::LOCK_SAVEPOINT);
            } else {
                $database->pdo()->beginTransaction();
            }
        } catch (Throwable) {
            return false;
        }

        try {
            // Local to this transaction or savepoint, so a pooler cannot split them; the lock survives its rollback.
            $database->query("SELECT set_config('lock_timeout', ?, true)", [self::LOCK_WAIT_SECONDS . 's']);
            $database->query('SELECT pg_advisory_lock(?, ?)', $key);
            $granted = true;
        } catch (Throwable) {
            $granted = false;
        }

        try {
            if ($nested) {
                $database->query('ROLLBACK TO SAVEPOINT ' . self::LOCK_SAVEPOINT);
                $database->query('RELEASE SAVEPOINT ' . self::LOCK_SAVEPOINT);
            } else {
                $database->pdo()->rollBack();
            }
        } catch (Throwable) {
            // Only a lost connection gets here.
        }

        return $granted;
    }

    private function releaseLock(): void
    {
        $lockedId = $this->lockedId();

        if ($lockedId === null) {
            return;
        }

        $key = [self::ADVISORY_LOCK_NAMESPACE, self::advisoryLockKey($lockedId)];
        $released = $this->bestEffort(
            fn (): bool => $this->database()->selectBool('SELECT pg_advisory_unlock(?, ?)', $key),
        );

        // Kept on failure so close() can retry.
        if ($released === null) {
            return;
        }

        $this->lockedId = null;

        if (!$released) {
            $this->stopLocking();
        }
    }

    private function stopLocking(): void
    {
        $this->locking = false;
        trigger_error(
            'DatabaseSessionHandler released a session lock on a database connection that does not hold it, so the '
            . 'lock stays held on another server connection. Transaction pooling (PgBouncer pool_mode=transaction) '
            . 'causes this: construct the handler with lockSessions: false there. Locking is now off for the rest of '
            . 'this request.',
            E_USER_WARNING,
        );
    }

    /**
     * @template T
     * @param callable(): T $statement
     * @return T|null Null when the statement failed.
     */
    private function bestEffort(callable $statement): mixed
    {
        try {
            return $this->database()->inTransaction() ? $this->database()->transaction($statement) : $statement();
        } catch (Throwable) {
            return null;
        }
    }

    /** Not hashtext(), which is an undocumented PostgreSQL internal. */
    private static function advisoryLockKey(#[\SensitiveParameter] string $id): int
    {
        $hash = crc32($id);

        return $hash >= 0x80000000 ? $hash - 0x100000000 : $hash;
    }

    private function supportsAdvisoryLocks(): bool
    {
        if ($this->driver === null) {
            $database = $this->database();

            try {
                $this->driver = (string) $database->pdo()->getAttribute(PDO::ATTR_DRIVER_NAME);
            } catch (Throwable) {
                $this->driver = '';
            }
        }

        return $this->driver === 'pgsql';
    }
}
