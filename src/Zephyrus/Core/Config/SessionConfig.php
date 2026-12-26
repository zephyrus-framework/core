<?php

declare(strict_types=1);

namespace Zephyrus\Core\Config;

/**
 * Immutable configuration of the PHP session and its cookie, which carries no Domain attribute.
 * `secure` is true, false or 'auto' (the default, Secure on HTTPS requests): read it with resolveSecure().
 * Cookies a browser would discard are refused: SameSite=None without Secure, a `__Host-` or `__Secure-`
 * name that can never be Secure, and a `__Host-` name whose path is not '/'.
 */
final readonly class SessionConfig
{
    /** @var array<string> */
    private const VALID_SAME_SITE = ['Strict', 'Lax', 'None'];

    private const IDLE_TIMEOUT_RULE = 'must be a positive whole number of seconds';

    private const EXPIRE_COLUMN_MAX = 2_147_483_647;

    /** Accepted keys per property, preferred first. */
    private const array SPELLINGS = [
        'name' => ['name'],
        'lifetime' => ['lifetime'],
        'httpOnly' => ['httpOnly', 'http_only'],
        'secure' => ['secure'],
        'sameSite' => ['sameSite', 'same_site'],
        'cookiePath' => ['cookiePath', 'cookie_path'],
        'idleTimeout' => ['idleTimeout', 'idle_timeout'],
    ];

    /**
     * @param bool $secure     Force the Secure attribute on regardless of the request.
     * @param bool $secureAuto Add Secure when the request is HTTPS. Ignored when $secure is true.
     *                         Defaults to false for positional callers; fromArray() turns it on.
     * @param ?int $idleTimeout Seconds, applied by SessionManager::start() as session.gc_maxlifetime.
     *                         DatabaseSessionHandler refuses a session idle longer on read.
     */
    public function __construct(
        public string $name,
        public int $lifetime,
        public bool $httpOnly,
        public bool $secure,
        public string $sameSite,
        public string $cookiePath,
        public bool $secureAuto = false,
        public ?int $idleTimeout = null,
    ) {
        // Also checked here, so a directly built object cannot hold a cookie browsers would drop.
        if (trim($this->name) === '') {
            throw ConfigurationException::invalidValue('session', 'name', $this->name, 'must not be empty');
        }

        if ($this->lifetime < 0) {
            throw ConfigurationException::invalidValue('session', 'lifetime', $this->lifetime, 'must be 0 or greater');
        }

        if ($this->idleTimeout !== null && $this->idleTimeout <= 0) {
            throw ConfigurationException::invalidValue('session', 'idleTimeout', $this->idleTimeout, self::IDLE_TIMEOUT_RULE);
        }

        $longestIdleTimeout = self::EXPIRE_COLUMN_MAX - time();
        if ($this->idleTimeout !== null && $this->idleTimeout > $longestIdleTimeout) {
            throw ConfigurationException::invalidValue(
                'session',
                'idleTimeout',
                $this->idleTimeout,
                sprintf(
                    'must be at most %d seconds so that now plus the timeout fits the INTEGER expire column',
                    $longestIdleTimeout,
                ),
            );
        }

        if (!in_array($this->sameSite, self::VALID_SAME_SITE, strict: true)) {
            throw ConfigurationException::invalidValue(
                'session',
                'sameSite',
                $this->sameSite,
                sprintf('must be one of: %s', implode(', ', self::VALID_SAME_SITE)),
            );
        }

        $this->assertCookieCanBeStored();
    }

    /**
     * Builds from a key-value array, camelCase or snake_case, one spelling per setting.
     *
     * @param array<string, mixed> $values
     * @throws ConfigurationException on an unknown key, two spellings of one setting, a non-boolean secure or
     *         httpOnly, an idleTimeout that is not a positive integer within range, or any constructor rule
     *         (empty name, negative lifetime, unknown sameSite, or a combination browsers would discard).
     */
    public static function fromArray(array $values): self
    {
        $keys = ConfigKeys::read('session', $values, self::SPELLINGS);

        $rawSecure = $keys->value('secure');
        $auto = $rawSecure === null
            || (is_string($rawSecure) && strtolower(trim($rawSecure)) === 'auto');

        return new self(
            name:       (string) ($keys->value('name') ?? 'PHPSESSID'),
            lifetime:   (int) ($keys->value('lifetime') ?? 0),
            httpOnly:   $keys->boolean('httpOnly', true),
            secure:     !$auto && $keys->boolean('secure', false),
            sameSite:   (string) ($keys->value('sameSite') ?? 'Lax'),
            cookiePath: (string) ($keys->value('cookiePath') ?? '/'),
            secureAuto: $auto,
            idleTimeout: self::idleTimeoutFrom($keys->value('idleTimeout')),
        );
    }

    /** A cast would read '30m' as 30 seconds and 'abc' as 0. */
    private static function idleTimeoutFrom(mixed $value): ?int
    {
        if ($value === null || is_int($value)) {
            return $value;
        }

        // Leading zeros are dropped so '0600' reads as decimal.
        $digits = is_string($value) && preg_match('/\A[0-9]+\z/', $value) === 1 ? ltrim($value, '0') : '';

        if ($digits !== '') {
            $seconds = filter_var($digits, FILTER_VALIDATE_INT);

            if ($seconds === false) {
                throw ConfigurationException::invalidValue('session', 'idleTimeout', $value, 'is too large');
            }

            return $seconds;
        }

        throw ConfigurationException::invalidValue(
            'session',
            'idleTimeout',
            $value,
            self::IDLE_TIMEOUT_RULE,
        );
    }

    /**
     * Whether the cookie carries the Secure attribute for this request.
     *
     * @param bool $requestIsSecure Whether the request arrived over HTTPS. The caller decides, since
     *   only it knows whether a forwarded protocol header is trusted (SessionMiddleware uses the
     *   answer Request resolved against the trusted-header allowlist).
     */
    public function resolveSecure(bool $requestIsSecure): bool
    {
        return $this->secure || ($this->secureAuto && $requestIsSecure);
    }

    private function secureIsPossible(): bool
    {
        return $this->secure || $this->secureAuto;
    }

    private function assertCookieCanBeStored(): void
    {
        if ($this->sameSite === 'None' && !$this->secureIsPossible()) {
            throw ConfigurationException::invalidValue(
                'session',
                'sameSite',
                $this->sameSite,
                'requires secure to be true or auto: browsers discard a SameSite=None cookie without Secure',
            );
        }

        if (str_starts_with($this->name, '__Host-')) {
            if (!$this->secureIsPossible()) {
                throw ConfigurationException::invalidValue(
                    'session',
                    'name',
                    $this->name,
                    'uses the __Host- prefix, which requires secure to be true or auto',
                );
            }

            if ($this->cookiePath !== '/') {
                throw ConfigurationException::invalidValue(
                    'session',
                    'cookiePath',
                    $this->cookiePath,
                    'must be "/" when the session name has the __Host- prefix',
                );
            }

            return;
        }

        if (str_starts_with($this->name, '__Secure-') && !$this->secureIsPossible()) {
            throw ConfigurationException::invalidValue(
                'session',
                'name',
                $this->name,
                'uses the __Secure- prefix, which requires secure to be true or auto',
            );
        }
    }
}
