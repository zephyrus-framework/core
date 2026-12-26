<?php

declare(strict_types=1);

namespace Zephyrus\Session;

use LogicException;
use Zephyrus\Core\App;
use Zephyrus\Core\Config\SessionConfig;
use Zephyrus\Exceptions\MessageValue;

/** Wraps PHP's native session functions, or an in-memory array for tests. */
final class SessionManager
{
    /** @var array<string, mixed>|null */
    private ?array $overrideStorage;

    private ?\SessionHandlerInterface $handler = null;

    private string $simulatedId = '';

    /**
     * @param array<string, mixed>|null $overrideStorage When non-null, replaces $_SESSION and starts no PHP session.
     */
    public function __construct(?array $overrideStorage = null)
    {
        $this->overrideStorage = $overrideStorage;

        if ($overrideStorage !== null) {
            $this->simulatedId = self::mintSimulatedId();
        }
    }

    /**
     * Registers a custom save handler, before start(); in override mode it is only recorded.
     *
     * @throws SessionException
     */
    public function setHandler(\SessionHandlerInterface $handler): void
    {
        if ($this->overrideStorage !== null) {
            $this->handler = $handler;

            return;
        }

        if (!self::quietly(static fn (): bool => session_set_save_handler($handler, true), $phpWarning)) {
            throw SessionException::saveHandlerRefused($phpWarning);
        }

        $this->handler = $handler;
    }

    public function handler(): ?\SessionHandlerInterface
    {
        return $this->handler;
    }

    /**
     * Configures and starts the PHP session in strict mode; starts none when one is active or in override mode.
     * Strict mode is inert unless the save handler has validateId(); regenerate() on privilege change stops fixation.
     * A configured idleTimeout is enforced on read only by DatabaseSessionHandler.
     *
     * @param bool|null $requestIsSecure Null reads $_SERVER['HTTPS'] only, never a forwarded header.
     *
     * @throws SessionException when output has already been sent or PHP refuses to start the session.
     */
    public function start(SessionConfig $config, ?bool $requestIsSecure = null): void
    {
        if ($this->overrideStorage !== null) {
            if ($this->simulatedId === '') {
                $this->simulatedId = self::mintSimulatedId();
            }

            return;
        }

        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }

        if (headers_sent($file, $line)) {
            throw SessionException::outputAlreadySent(new \ErrorException(
                sprintf('Session cannot be started after headers have already been sent (sent from %s on line %d)', $file, $line),
                0,
                E_WARNING,
                $file,
                $line,
            ));
        }

        ini_set('session.use_strict_mode', '1');

        if ($config->idleTimeout !== null) {
            ini_set('session.gc_maxlifetime', (string) $config->idleTimeout);
        }

        $this->warnIfHandlerCannotHonourStrictMode();
        $this->warnIfIdleTimeoutIsNotEnforced($config);
        session_name($config->name);
        session_set_cookie_params([
            'lifetime' => $config->lifetime,
            'path'     => $config->cookiePath,
            'secure'   => $config->resolveSecure($requestIsSecure ?? self::serverReportsHttps()),
            'httponly' => $config->httpOnly,
            'samesite' => self::cookieSameSite($config->sameSite),
        ]);

        if (!self::quietly(static fn (): bool => session_start(), $phpWarning)) {
            throw SessionException::startRefused($phpWarning);
        }
    }

    /**
     * @return 'Strict'|'Lax'|'None'
     */
    private static function cookieSameSite(string $value): string
    {
        return match ($value) {
            'Strict' => 'Strict',
            'Lax' => 'Lax',
            'None' => 'None',
            default => throw new LogicException('Unsupported SameSite value ' . MessageValue::quote($value) . '.'),
        };
    }

    /** No forwarded-protocol header here: there is no trusted-proxy allowlist to vet it. */
    private static function serverReportsHttps(): bool
    {
        $https = $_SERVER['HTTPS'] ?? '';

        return is_string($https) && $https !== '' && strtolower($https) !== 'off';
    }

    private function warnIfIdleTimeoutIsNotEnforced(SessionConfig $config): void
    {
        if ($config->idleTimeout === null || $this->handler !== null || ini_get('session.save_handler') !== 'files') {
            return;
        }

        if (!App::isDebug()) {
            return;
        }

        trigger_error(
            'The session idle timeout is only a garbage-collection age with the files save handler: nothing '
            . 'checks how long a session sat idle when it is read, so it is resumed. Register '
            . 'DatabaseSessionHandler through setHandler() to enforce it, or remove idleTimeout and set '
            . 'session.gc_maxlifetime if a garbage-collection age is all you need.',
            E_USER_WARNING,
        );
    }

    private function warnIfHandlerCannotHonourStrictMode(): void
    {
        // PHP calls a validateId() method whether or not the handler declares an interface for it.
        if ($this->handler === null || method_exists($this->handler, 'validateId')) {
            return;
        }

        if (!App::isDebug()) {
            return;
        }

        trigger_error(
            sprintf(
                'Session save handler %s has no validateId() method, so PHP '
                . 'skips its session.use_strict_mode check and will ADOPT a client-supplied session id. '
                . 'Implement validateId() to reject an id that does not already exist.',
                $this->handler::class,
            ),
            E_USER_WARNING,
        );
    }

    /**
     * Rotates the session id, to call on each privilege change; $deleteOld removes the old data.
     *
     * @throws SessionException when no session is active or PHP refuses the rotation.
     */
    public function regenerate(bool $deleteOld = true): void
    {
        if ($this->overrideStorage !== null) {
            $this->simulatedId = self::mintSimulatedId();

            return;
        }

        $this->assertSessionActive('regenerate the session id');

        if (!self::quietly(static fn (): bool => session_regenerate_id($deleteOld), $phpWarning)) {
            throw SessionException::regenerationRefused($phpWarning);
        }
    }

    /**
     * Destroys the session and its data; does nothing when none exists.
     *
     * @throws SessionException when PHP or the handler refuses, or the session is closed but still has an id.
     */
    public function destroy(): void
    {
        if ($this->overrideStorage !== null) {
            $this->overrideStorage = [];
            $this->simulatedId = '';
            return;
        }

        if (session_status() === PHP_SESSION_ACTIVE) {
            $_SESSION = [];

            if (!self::quietly(static fn (): bool => session_destroy(), $phpWarning)) {
                throw SessionException::destructionRefused($phpWarning);
            }

            return;
        }

        if (session_id() !== '') {
            throw SessionException::notActiveForDestruction();
        }
    }

    /** The id of the active session (simulated in override mode), or '' when no session is active. */
    public function id(): string
    {
        if ($this->overrideStorage !== null) {
            return $this->simulatedId;
        }

        return session_status() === PHP_SESSION_ACTIVE ? (string) session_id() : '';
    }

    private static function mintSimulatedId(): string
    {
        return bin2hex(random_bytes(16));
    }

    /** Whether a session is active; always true in override mode. */
    public function isStarted(): bool
    {
        if ($this->overrideStorage !== null) {
            return true;
        }

        return session_status() === PHP_SESSION_ACTIVE;
    }

    /** Returns $default when the key is absent or no session was read. */
    public function get(string $key, mixed $default = null): mixed
    {
        $this->assertValidKey($key);

        $storage = $this->loadedData() ?? [];

        return array_key_exists($key, $storage) ? $storage[$key] : $default;
    }

    /**
     * @throws SessionException when no session is active.
     */
    public function set(string $key, mixed $value): void
    {
        $this->assertValidKey($key);

        if ($this->overrideStorage !== null) {
            $this->overrideStorage[$key] = $value;
            return;
        }

        $this->assertWritable($key);

        $_SESSION[$key] = $value;
    }

    /** True when the key is present, even with a null value; false when no session was read. */
    public function has(string $key): bool
    {
        $this->assertValidKey($key);

        $storage = $this->loadedData() ?? [];

        return array_key_exists($key, $storage);
    }

    /**
     * Does nothing when the key is absent from a session that was read.
     *
     * @throws SessionException when no session is active, unless the session was read and lacks the key.
     */
    public function remove(string $key): void
    {
        $this->assertValidKey($key);

        $loaded = $this->loadedData();
        if ($loaded !== null && !array_key_exists($key, $loaded)) {
            return;
        }

        if ($this->overrideStorage !== null) {
            unset($this->overrideStorage[$key]);
            return;
        }

        $this->assertWritable($key);

        unset($_SESSION[$key]);
    }

    /**
     * Returns an empty array when no session was read.
     *
     * @return array<string, mixed>
     */
    public function all(): array
    {
        return $this->loadedData() ?? [];
    }

    /**
     * Reads a value and removes it, for one-time messages across a redirect.
     *
     * @throws SessionException when the key exists and no session is active.
     */
    public function flash(string $key, mixed $default = null): mixed
    {
        $value = $this->get($key, $default);

        if ($this->has($key)) {
            $this->remove($key);
        }

        return $value;
    }

    private function assertValidKey(string $key): void
    {
        if ($key === '') {
            throw SessionException::invalidKey($key);
        }
    }

    /**
     * @return array<string, mixed>|null Null when no session has been read.
     */
    private function loadedData(): ?array
    {
        if ($this->overrideStorage !== null) {
            return $this->overrideStorage;
        }

        return isset($_SESSION) ? $_SESSION : null;
    }

    private function assertWritable(string $key): void
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            throw SessionException::noActiveSessionForWrite($key);
        }
    }

    private function assertSessionActive(string $operation): void
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            throw SessionException::noActiveSession($operation);
        }
    }

    /**
     * PHP's warning carries server paths: it is handed back for logging, never displayed.
     *
     * @param callable(): bool $call
     */
    private static function quietly(callable $call, ?\ErrorException &$phpWarning): bool
    {
        $phpWarning = null;
        set_error_handler(static function (int $severity, string $message, string $file, int $line) use (&$phpWarning): bool {
            $phpWarning = new \ErrorException($message, 0, $severity, $file, $line);

            return true;
        });

        try {
            return $call();
        } finally {
            restore_error_handler();
        }
    }
}
