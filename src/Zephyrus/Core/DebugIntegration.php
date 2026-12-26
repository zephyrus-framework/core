<?php

declare(strict_types=1);

namespace Zephyrus\Core;

use ArrayIterator;
use ArrayObject;
use Closure;
use InvalidArgumentException;
use PHPMailer\PHPMailer\PHPMailer;
use ReflectionClass;
use ReflectionFunction;
use ReflectionMethod;
use ReflectionProperty;
use SensitiveParameterValue;
use Tracy\Debugger;
use Tracy\Dumper;
use Tracy\Dumper\Describer;
use Tracy\Dumper\Value;
use Tracy\Logger;
use Zephyrus\Core\Config\ConfigSection;

/**
 * Wires the Tracy debugger and decides which clients may see its rendered output.
 *
 * The Bluescreen shows stack arguments, request headers, form fields and cookies, masked by name only: admit only
 * clients you trust with every secret.
 * For a client not admitted, Tracy runs in production mode: PHP errors go to the log directory and email given to
 * initialize(), or to PHP's error log when there is no directory.
 * Debugger::enable() sets zend.exception_ignore_args=0 process-wide: every trace, logged too, carries real arguments.
 */
final class DebugIntegration
{
    private const int MIN_SECRET_LENGTH = 16;

    private static ?Closure $frameworkScrubber = null;

    /** @var list<string> Application-specific exact names (the session cookie), set by initialize(). */
    private static array $applicationKeys = [];

    private static ?string $refusalHint = null;

    /** @var array<class-string, array<string, array{string, class-string, int}>> Cache of declaredProperties(). */
    private static array $declaredProperties = [];

    /** Exact key names masked by dump(), the debug bar and the Bluescreen. */
    public const array SENSITIVE_KEYS = [
        'smtpPassword',
        'password',
        'passwordPepper',
        'password_pepper',
        'pepper',
        'throttleKey',
        'throttle_key',
        '_csrf_token',
        'encryptionKey',
        'encryption_key',
        'secret',
        'token',
        'access_token',
        'refresh_token',
        'id_token',
        'reset_token',
        'apiKey',
        'api_key',
        'privateKey',
        'private_key',
        'cookie',
        'set-cookie',
        'authorization',
        'proxy-authorization',
        'x-csrf-token',
        'x-xsrf-token',
        'x-api-key',
        'x-auth-token',
        'tracy-debug',
        'referer',
        'x-original-url',
        'x-original-uri',
        'x-rewrite-url',
        'x-forwarded-uri',
        'x-forwarded-url',
        'hx-current-url',
        'x-envoy-original-path',
        'x-waws-unencoded-url',
    ];

    /**
     * Class properties masked by Tracy's Class::$property form.
     * Exception and Error traces are masked whole in property dumps; the Bluescreen stack masks arguments by name only.
     * dump((array) $object) exposes private properties under mangled keys no exporter can mask: dump the object itself.
     */
    public const array SENSITIVE_PROPERTIES = [
        'Zephyrus\Http\RequestBody::$raw',
        'Zephyrus\Http\Uri::$url',
        'Zephyrus\Http\Uri::$queryString',
        'Zephyrus\Http\Uri::$fragment',
        'Zephyrus\Data\DatabaseException::$driverMessage',
        'Zephyrus\Mailer\MailerException::$transportMessage',
        'Zephyrus\Mailer\Mailer::$mail',
        'Zephyrus\Mailer\Mailer::$htmlBody',
        'Zephyrus\Mailer\Mailer::$textBody',
        'Zephyrus\Core\ApplicationBuilder::$debugAllowedClients',
        'Zephyrus\Http\Response::$cookies',
        'Exception::$trace',
        'Error::$trace',
        'Exception::$string',
        'Error::$string',
    ];

    /**
     * Name patterns masked by the Bluescreen scrubber and closure captures; dump() and the bar use exact names only.
     * It skips int, float, bool and null: add a numeric secret to both keysToHide lists (Debugger, BlueScreen).
     */
    public const string SENSITIVE_KEY_PATTERN = '/password|passwd|passphrase|secret|token|pepper|api[_-]?key|private[_-]?key|credential|authorization|auth_pw|cookie|sessid|throttle|tracy-debug/i';

    /**
     * Enables Tracy when debug is on; when off, only sets productionMode, so that dump() prints nothing.
     *
     * @param string|null          $logDirectory   Null keeps Debugger::$logDirectory; none at all logs to error_log.
     * @param string|string[]|null $allowedClients Exact addresses, or `<secret>@address` (secret of 16+ characters,
     *                                             sent in the `tracy-debug` cookie). Null admits only a direct
     *                                             loopback client under php -S, and a bare loopback entry admits
     *                                             no forwarded request. Anyone admitted can read live secrets.
     * @param string|null          $sessionName    The session cookie name, masked like SENSITIVE_KEYS.
     * @param string               $serverApi      The SAPI name; without an allowlist, only `cli-server` admits one.
     * @throws InvalidArgumentException on an empty secret, a secret shorter than 16 characters, an empty address,
     *                                  a range in the address, or an array entry that is not a string or holds
     *                                  whitespace or a comma.
     */
    public static function initialize(
        bool $debug,
        ?string $logDirectory = null,
        ?string $email = null,
        #[\SensitiveParameter] string|array|null $allowedClients = null,
        ?string $sessionName = null,
        string $serverApi = PHP_SAPI,
    ): void {
        $clients = self::allowedClientList($allowedClients);
        self::$refusalHint = null;

        if (!$debug) {
            Debugger::$productionMode = true;

            return;
        }

        $admitted = self::admitsClient($clients, $serverApi);
        if (!$admitted) {
            self::$refusalHint = self::describeRefusal($clients !== null);
        }

        Debugger::enable(
            $admitted ? Debugger::Development : Debugger::Production,
            $logDirectory,
            $email,
        );

        // Tracy's default logger cannot write without a directory, and would drop what it catches.
        $logger = Debugger::getLogger();
        if ($logger instanceof Logger && $logger::class === Logger::class && ($logger->directory ?? '') === '') {
            Debugger::setLogger(new TracyErrorLogLogger());
        }

        self::installSecretMasking($sessionName);
    }

    /**
     * Why debug is on but the client got the production page, or null when debug is off or the client is admitted.
     *
     * @internal Read by HttpKernel to explain a 500 in the error log.
     */
    public static function refusalHint(): ?string
    {
        return self::$refusalHint;
    }

    private static function describeRefusal(bool $hasAllowlist): string
    {
        if (!$hasAllowlist) {
            return 'the debugger admits no client without an allowlist, except a direct loopback client under php -S; '
                . 'see withDebugClientAllowlist()';
        }

        $address = $_SERVER['REMOTE_ADDR'] ?? null;
        if (!is_string($address) || filter_var($address, FILTER_VALIDATE_IP) === false) {
            return 'the debugger did not admit this client: REMOTE_ADDR is missing or not an IP address';
        }

        if (self::carriesForwardingHeader()) {
            return 'the debugger did not admit ' . $address . ', which forwarded the request; add <secret>@'
                . $address . ' to withDebugClientAllowlist() and send <secret> as the tracy-debug cookie';
        }

        return 'the debugger did not admit ' . $address . '; add <secret>@' . $address
            . ' to withDebugClientAllowlist() and send <secret> as the tracy-debug cookie, or add ' . $address
            . ' alone if it is your own machine';
    }

    /**
     * Whether this boot's client gets the debugger: one the allowlist names or, without one, a direct loopback
     * client under PHP's built-in server.
     *
     * @param list<string>|null $clients An allowlist returned by allowedClientList().
     * @param string            $serverApi The SAPI name; without an allowlist, only `cli-server` admits one.
     * @internal Shared by ApplicationBuilder::build() and initialize().
     */
    public static function admitsClient(#[\SensitiveParameter] ?array $clients, string $serverApi = PHP_SAPI): bool
    {
        if ($clients !== null) {
            return self::isListedClient($clients);
        }

        if ($serverApi !== 'cli-server') {
            return false;
        }

        $address = $_SERVER['REMOTE_ADDR'] ?? null;
        if (is_string($address) && self::isLoopback($address) && isset($_SERVER['HTTP_X_REAL_IP'])) {
            return false;
        }

        return Debugger::detectDebugMode();
    }

    /** @param list<string> $clients */
    private static function isListedClient(#[\SensitiveParameter] array $clients): bool
    {
        $address = $_SERVER['REMOTE_ADDR'] ?? null;
        if (!is_string($address) || $address === '') {
            return false;
        }

        $secret = $_COOKIE[Debugger::CookieSecret] ?? null;
        $presented = is_string($secret) ? $secret . '@' . $address : null;
        $bareAddressAdmits = !self::isLoopback($address)
            || !self::carriesForwardingHeader();

        foreach ($clients as $entry) {
            if (($bareAddressAdmits && $entry === $address) || ($presented !== null && hash_equals($entry, $presented))) {
                return true;
            }
        }

        return false;
    }

    private static function carriesForwardingHeader(): bool
    {
        return isset($_SERVER['HTTP_X_FORWARDED_FOR'])
            || isset($_SERVER['HTTP_FORWARDED'])
            || isset($_SERVER['HTTP_X_REAL_IP']);
    }

    private static function isLoopback(string $address): bool
    {
        $packed = filter_var($address, FILTER_VALIDATE_IP) === false ? false : inet_pton($address);
        if ($packed === false) {
            return false;
        }

        if (strlen($packed) === 16 && str_starts_with($packed, str_repeat("\0", 10) . "\xff\xff")) {
            $packed = substr($packed, 12);
        }

        return strlen($packed) === 4 ? $packed[0] === "\x7f" : $packed === str_repeat("\0", 15) . "\x01";
    }

    /**
     * Validates a debug client allowlist and returns its entries, or null when it names none.
     * Refusal messages name the entry's position, never its secret.
     *
     * @param string|array<mixed>|null $clients
     * @return list<string>|null
     * @throws InvalidArgumentException on an empty secret, a secret shorter than 16 characters, an empty address,
     *                                  a range in the address, or an array entry that is not a string or holds
     *                                  whitespace or a comma.
     * @internal Shared by ApplicationBuilder::withDebugClientAllowlist() and initialize().
     */
    public static function allowedClientList(#[\SensitiveParameter] string|array|null $clients): ?array
    {
        if ($clients === null) {
            return null;
        }

        if (is_string($clients)) {
            $entries = preg_split('#[,\s]+#', $clients, -1, PREG_SPLIT_NO_EMPTY) ?: [];
            foreach ($entries as $index => $entry) {
                self::assertAllowedClientEntry($index + 1, $entry);
            }

            return $entries === [] ? null : $entries;
        }

        $entries = [];
        $position = 0;
        foreach ($clients as $entry) {
            ++$position;
            if (!is_string($entry)) {
                throw new InvalidArgumentException('Debug client allowlist entry ' . $position . ' is not a string.');
            }
            if (preg_match('#\A[,\s]*\z#', $entry) === 1) {
                continue;
            }
            if (preg_match('#[,\s]#', $entry) === 1) {
                throw new InvalidArgumentException(
                    'Debug client allowlist entry ' . $position
                    . ' holds whitespace or a comma: pass each address as its own array entry.',
                );
            }
            self::assertAllowedClientEntry($position, $entry);
            $entries[] = $entry;
        }

        return $entries === [] ? null : $entries;
    }

    /** @throws InvalidArgumentException */
    private static function assertAllowedClientEntry(int $position, #[\SensitiveParameter] string $entry): void
    {
        $at = strpos($entry, '@');
        if ($at === 0) {
            throw new InvalidArgumentException(
                'Debug client allowlist entry ' . $position . ' has an empty secret before "@": with no tracy-debug '
                . 'cookie it would admit every client at that address. Set a secret, or list the bare address if that '
                . 'is intended.',
            );
        }
        if ($at !== false && $at < self::MIN_SECRET_LENGTH) {
            throw new InvalidArgumentException(
                'Debug client allowlist entry ' . $position . ' has a secret shorter than 16 characters before "@": '
                . 'the tracy-debug cookie is all that guards the debugger at that address. Use a longer random secret.',
            );
        }
        if ($at !== false && $at === strlen($entry) - 1) {
            throw new InvalidArgumentException('Debug client allowlist entry ' . $position . ' has no address after "@".');
        }
        $address = $at === false ? $entry : substr($entry, $at + 1);
        if (str_contains($address, '/')) {
            throw new InvalidArgumentException(
                'Debug client allowlist entry ' . $position
                . ' is a range: Tracy matches exact addresses only, so list each address.',
            );
        }
    }

    /**
     * Keeps dump() silent when no configuration decided debug mode.
     * To enable Tracy by hand, do it before build() or pass Debugger::enable() a mode, else production mode applies.
     */
    public static function initializeWithoutConfiguration(): void
    {
        self::$refusalHint = null;

        if (!Debugger::isEnabled()) {
            self::initialize(debug: false);
        }
    }

    /**
     * Registers SENSITIVE_KEYS, SENSITIVE_PROPERTIES and $sessionName with Tracy's masking, without enabling Tracy.
     * It replaces any exporter set earlier for a config section, closure, ArrayIterator, ArrayObject or PHPMailer.
     */
    public static function installSecretMasking(?string $sessionName = null): void
    {
        if ($sessionName !== null) {
            self::$applicationKeys = array_values(array_unique([...self::$applicationKeys, $sessionName]));
        }

        // Entries become public properties so Tracy's sensitivity check still sees them.
        // @phpstan-ignore assign.propertyType (Tracy's phpdoc omits callables, its Describer invokes any)
        Dumper::$objectExporters[ConfigSection::class] = static function (ConfigSection $section, Value $value, Describer $describer): void {
            foreach ($section->toArray() as $key => $entry) {
                $describer->addPropertyTo($value, (string) $key, $entry, Value::PropertyPublic, null, $section::class);
            }
        };

        // @phpstan-ignore assign.propertyType (same as above)
        Dumper::$objectExporters[Closure::class] = self::exposeClosure(...);

        // @phpstan-ignore assign.propertyType (same as above)
        Dumper::$objectExporters[ArrayIterator::class] = self::exposeArrayIterator(...);

        // @phpstan-ignore assign.propertyType (same as above)
        Dumper::$objectExporters[ArrayObject::class] = self::exposeArrayObject(...);

        // @phpstan-ignore assign.propertyType (same as above)
        Dumper::$objectExporters[PHPMailer::class] = self::exposePhpMailer(...);

        $hidden = array_values(array_unique([
            ...self::SENSITIVE_KEYS,
            ...self::SENSITIVE_PROPERTIES,
            ...self::$applicationKeys,
        ]));

        Debugger::$keysToHide = array_values(array_unique(array_merge(Debugger::$keysToHide, $hidden)));

        $blueScreen = Debugger::getBlueScreen();
        $blueScreen->keysToHide = array_values(array_unique(array_merge($blueScreen->keysToHide, $hidden)));

        // Not scrubbable (phpinfo output): an app wanting it back sets showEnvironment = true after build().
        $blueScreen->showEnvironment = false;

        $current = $blueScreen->scrubber;
        if ($current !== null && $current === self::$frameworkScrubber) {
            return;
        }

        // Composed, not replaced: an application scrubber set before boot still applies.
        $previous = $current;
        $frameworkScrubber = static fn (string $key, mixed $value, ?string $class): bool
            => self::isSensitiveEntry($key, $value)
            || ($previous !== null && (bool) $previous($key, $value, $class));

        self::$frameworkScrubber = $frameworkScrubber;
        $blueScreen->scrubber = $frameworkScrubber;
    }

    /** Tracy adds captured variables as virtual properties, which it never checks for sensitivity. */
    private static function exposeClosure(Closure $closure, Value $value, Describer $describer): void
    {
        $reflection = new ReflectionFunction($closure);
        if ($describer->location) {
            $describer->addPropertyTo($value, 'file', $reflection->getFileName() . ':' . $reflection->getStartLine());
        }

        $parameters = [];
        foreach ($reflection->getParameters() as $parameter) {
            $parameters[] = '$' . $parameter->getName();
        }

        $value->value .= '(' . implode(', ', $parameters) . ')';

        $boundThis = $reflection->getClosureThis();
        if ($boundThis !== null) {
            $describer->addPropertyTo($value, 'this', null, described: new Value(Value::TypeText, get_debug_type($boundThis)));
        }

        $bindings = $reflection->getStaticVariables();
        if ($bindings === []) {
            return;
        }

        $use = new Value(Value::TypeObject);
        $use->depth = $value->depth + 1;
        foreach ($bindings as $name => $binding) {
            // Tracy masks a SensitiveParameterValue on the property path, whatever its key.
            if (!$binding instanceof SensitiveParameterValue && self::isSensitiveCapture($name, $binding, $describer)) {
                $binding = new SensitiveParameterValue($binding);
            }

            $describer->addPropertyTo($use, '$' . $name, $binding, Value::PropertyPublic);
        }

        $use->value = '$' . implode(', $', array_keys($bindings));
        $use->collapsed = true;
        $describer->addPropertyTo($value, 'use', null, described: $use);
    }

    /** @param ArrayIterator<array-key, mixed> $iterator */
    private static function exposeArrayIterator(ArrayIterator $iterator, Value $value, Describer $describer): void
    {
        self::exposeArrayContainer($iterator, ArrayIterator::class, $value, $describer);
    }

    /** @param ArrayObject<array-key, mixed> $container */
    private static function exposeArrayObject(ArrayObject $container, Value $value, Describer $describer): void
    {
        self::exposeArrayContainer($container, ArrayObject::class, $value, $describer);
    }

    /**
     * Tracy's (array) cast returns an ArrayIterator or ArrayObject's storage without STD_PROP_LIST, hence this copy.
     *
     * @param ArrayIterator<array-key, mixed>|ArrayObject<array-key, mixed> $container
     * @param class-string $storageClass
     */
    private static function exposeArrayContainer(ArrayIterator|ArrayObject $container, string $storageClass, Value $value, Describer $describer): void
    {
        $values = get_mangled_object_vars($container);
        $declared = self::declaredProperties($container::class);

        foreach (array_diff_key($values, $declared) as $key => $property) {
            $reference = $describer->getReferenceId($values, $key);
            $describer->addPropertyTo($value, (string) $key, $property, Value::PropertyDynamic, $reference);
        }

        foreach ($declared as $key => [$name, $class, $visibility]) {
            if (array_key_exists($key, $values)) {
                $describer->addPropertyTo(
                    $value,
                    $name,
                    $values[$key],
                    $visibility,
                    $describer->getReferenceId($values, $key),
                    $class,
                    $describer->describeEnumProperty($class, $name, $values[$key]),
                );
            } else {
                $virtual = (new ReflectionProperty($class, $name))->isVirtual();
                $state = new Value(Value::TypeText, $virtual ? '{virtual}' : 'unset');
                $describer->addPropertyTo($value, $name, null, $visibility, null, $class, $state);
            }
        }

        // Index 1 is the storage: the wrapped object, the array, or null when the object wraps itself.
        $storage = self::invokeSplMethod($container, $storageClass, '__serialize')[1];
        $describer->addPropertyTo($value, 'storage', $storage, Value::PropertyPrivate, null, $storageClass);
        $value->value .= ' (' . self::invokeSplMethod($container, $storageClass, 'count') . ')';
    }

    /**
     * Calls the SPL method itself, so a subclass override cannot change what the dump reads.
     *
     * @param ArrayIterator<array-key, mixed>|ArrayObject<array-key, mixed> $container
     * @param class-string $storageClass
     */
    private static function invokeSplMethod(ArrayIterator|ArrayObject $container, string $storageClass, string $method): mixed
    {
        return (new ReflectionMethod($storageClass, $method))->invoke($container);
    }

    /**
     * @param class-string $class
     * @return array<string, array{string, class-string, int}> The name, the declaring class and the visibility.
     */
    private static function declaredProperties(string $class): array
    {
        if (isset(self::$declaredProperties[$class])) {
            return self::$declaredProperties[$class];
        }

        $reflection = new ReflectionClass($class);
        $parent = $reflection->getParentClass();
        $inherited = $parent === false ? [] : self::declaredProperties($parent->getName());
        $own = [];
        foreach ($reflection->getProperties() as $property) {
            $name = $property->getName();
            if ($property->isStatic() || $property->getDeclaringClass()->getName() !== $class) {
                continue;
            }

            if ($property->isPrivate()) {
                $own["\0" . $class . "\0" . $name] = [$name, $class, Value::PropertyPrivate];
            } elseif ($property->isProtected()) {
                $own["\0*\0" . $name] = [$name, $class, Value::PropertyProtected];
            } else {
                $own[$name] = [$name, $class, Value::PropertyPublic];
                unset($inherited["\0*\0" . $name]);
            }
        }

        return self::$declaredProperties[$class] = $own + $inherited;
    }

    /** Allow-list of transport settings, so recipients, bodies and headers never reach a dump. */
    private static function exposePhpMailer(PHPMailer $mail, Value $value, Describer $describer): void
    {
        $describer->addPropertyTo($value, 'Host', $mail->Host, Value::PropertyPublic, null, PHPMailer::class);
        $describer->addPropertyTo($value, 'Port', $mail->Port, Value::PropertyPublic, null, PHPMailer::class);
        $describer->addPropertyTo($value, 'SMTPSecure', $mail->SMTPSecure, Value::PropertyPublic, null, PHPMailer::class);
        $describer->addPropertyTo($value, 'SMTPAuth', $mail->SMTPAuth, Value::PropertyPublic, null, PHPMailer::class);
        $describer->addPropertyTo($value, 'CharSet', $mail->CharSet, Value::PropertyPublic, null, PHPMailer::class);
    }

    /** Tracy checks a capture under its '$name' key, so its registries are consulted here with the bare name. */
    private static function isSensitiveCapture(string $name, mixed $binding, Describer $describer): bool
    {
        return self::isSensitiveEntry($name, $binding)
            || isset($describer->keysToHide[strtolower($name)])
            || ($describer->scrubber !== null && ($describer->scrubber)($name, $binding, null));
    }

    /**
     * Whether the name matches an exact sensitive name or SENSITIVE_KEY_PATTERN, ignoring case and a leading dollar sign.
     */
    public static function isSensitiveKey(string $key): bool
    {
        return self::matchesSensitivePattern($key) || self::isExactSensitiveName($key);
    }

    /** The name pattern skips int, float, bool and null, so a minimum password length stays readable. */
    private static function isSensitiveEntry(string $key, mixed $value): bool
    {
        if (self::isExactSensitiveName($key)) {
            return true;
        }

        $isReadableScalar = $value === null || is_bool($value) || is_int($value) || is_float($value);

        return !$isReadableScalar && self::matchesSensitivePattern($key);
    }

    private static function matchesSensitivePattern(string $key): bool
    {
        return preg_match(self::SENSITIVE_KEY_PATTERN, strtolower(ltrim($key, '$'))) === 1;
    }

    private static function isExactSensitiveName(string $key): bool
    {
        $name = strtolower(ltrim($key, '$'));

        return in_array($name, array_map(strtolower(...), [...self::SENSITIVE_KEYS, ...self::$applicationKeys]), true);
    }
}
