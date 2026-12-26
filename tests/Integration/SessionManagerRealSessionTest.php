<?php

declare(strict_types=1);

namespace Zephyrus\Tests\Integration;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Zephyrus\Core\App;
use Zephyrus\Core\Config\SessionConfig;
use Zephyrus\Session\SessionException;
use Zephyrus\Session\SessionManager;
use Zephyrus\Tests\Support\IsolatedSessionSavePath;

final class SessionManagerRealSessionTest extends TestCase
{
    use IsolatedSessionSavePath;

    protected function setUp(): void
    {
        $this->useIsolatedSessionSavePath();
    }

    protected function tearDown(): void
    {
        $this->removeIsolatedSessionSavePath();
        App::reset();
    }

    public function testIsStartedReturnsFalseWhenNoSessionStarted(): void
    {
        $session = new SessionManager();

        self::assertFalse($session->isStarted());
        self::assertSame(PHP_SESSION_NONE, session_status());
    }

    #[RunInSeparateProcess]
    public function testSetHandlerThrowsWhenPhpRefusesTheHandlerBecauseASessionIsActive(): void
    {
        session_start();

        $session = new SessionManager();
        $thrown  = null;

        try {
            $session->setHandler(new StrictModeAwareHandler());
        } catch (SessionException $exception) {
            $thrown = $exception;
        }

        self::assertInstanceOf(SessionException::class, $thrown);
        self::assertNull($session->handler(), 'a handler PHP refused must not be kept');
        self::assertSame('files', ini_get('session.save_handler'));
    }

    #[RunInSeparateProcess]
    public function testStartConfiguresAndStartsRealSession(): void
    {
        $session = new SessionManager();
        $config  = SessionConfig::fromArray([]);

        $session->start($config);

        self::assertTrue($session->isStarted());
        self::assertSame(PHP_SESSION_ACTIVE, session_status());
    }

    #[RunInSeparateProcess]
    public function testStartEnablesStrictSessionIdMode(): void
    {
        ini_set('session.use_strict_mode', '0');
        $session = new SessionManager();

        $session->start(SessionConfig::fromArray([]));

        self::assertSame('1', ini_get('session.use_strict_mode'));
    }

    #[RunInSeparateProcess]
    public function testStartRefusesToAdoptAClientSuppliedSessionId(): void
    {
        $planted = bin2hex(random_bytes(16));
        session_id($planted);

        $session = new SessionManager();
        $session->start(SessionConfig::fromArray([]));

        self::assertNotSame($planted, session_id(), 'an unknown client-supplied id must be discarded');
        self::assertNotSame('', session_id());
    }

    #[RunInSeparateProcess]
    public function testStartWarnsInDebugWhenTheHandlerCannotHonourStrictMode(): void
    {
        \Zephyrus\Core\App::setDebug(true);

        $handler = $this->strictModeBlindHandler();
        $session = new SessionManager();
        $session->setHandler($handler);

        $warnings = [];
        set_error_handler(static function (int $errno, string $message) use (&$warnings): bool {
            $warnings[] = $message;

            return true;
        }, E_USER_WARNING);

        try {
            $session->start(SessionConfig::fromArray([]));
        } finally {
            restore_error_handler();
        }

        self::assertSame([
            'Session save handler ' . $handler::class . ' has no validateId() method, so PHP skips its '
            . 'session.use_strict_mode check and will ADOPT a client-supplied session id. Implement validateId() '
            . 'to reject an id that does not already exist.',
        ], $warnings);
    }

    #[RunInSeparateProcess]
    public function testStartDoesNotWarnForAHandlerWithAPlainValidateIdMethod(): void
    {
        \Zephyrus\Core\App::setDebug(true);

        $session = new SessionManager();
        $session->setHandler(new PlainValidateIdHandler());

        $warnings = [];
        set_error_handler(static function (int $errno, string $message) use (&$warnings): bool {
            $warnings[] = $message;

            return true;
        }, E_USER_WARNING);

        try {
            $session->start(SessionConfig::fromArray([]));
        } finally {
            restore_error_handler();
        }

        self::assertSame([], $warnings);
    }

    #[RunInSeparateProcess]
    public function testStartDoesNotWarnForAHandlerThatValidatesIds(): void
    {
        \Zephyrus\Core\App::setDebug(true);

        $session = new SessionManager();
        $session->setHandler(new StrictModeAwareHandler());

        $warnings = [];
        set_error_handler(static function (int $errno, string $message) use (&$warnings): bool {
            $warnings[] = $message;

            return true;
        }, E_USER_WARNING);

        try {
            $session->start(SessionConfig::fromArray([]));
        } finally {
            restore_error_handler();
        }

        self::assertSame([], $warnings);
    }

    #[RunInSeparateProcess]
    public function testStartDoesNotWarnAboutStrictModeWhenAProductionBuildRefusedDebug(): void
    {
        $logFile = tempnam(sys_get_temp_dir(), 'zephyrus-debug-guard-');
        self::assertIsString($logFile);
        ini_set('error_log', $logFile);

        try {
            \Zephyrus\Core\ApplicationBuilder::fromConfiguration(\Zephyrus\Core\Config\Configuration::fromArray([
                'application' => ['environment' => 'production', 'debug' => true],
            ]))->build();
        } finally {
            @unlink($logFile);
        }

        $session = new SessionManager();
        $session->setHandler($this->strictModeBlindHandler());

        $warnings = [];
        set_error_handler(static function (int $errno, string $message) use (&$warnings): bool {
            $warnings[] = $message;

            return true;
        }, E_USER_WARNING);

        try {
            $session->start(SessionConfig::fromArray([]));
        } finally {
            restore_error_handler();
        }

        self::assertSame([], $warnings);
    }

    #[RunInSeparateProcess]
    public function testStartSetsSecureWhenTheRequestArrivedOverHttps(): void
    {
        $session = new SessionManager();

        $session->start(SessionConfig::fromArray([]), requestIsSecure: true);

        self::assertTrue(session_get_cookie_params()['secure']);
    }

    #[RunInSeparateProcess]
    public function testStartLeavesTheCookieInsecureOnAPlainHttpRequest(): void
    {
        $session = new SessionManager();

        $session->start(SessionConfig::fromArray([]), requestIsSecure: false);

        self::assertFalse(session_get_cookie_params()['secure']);
    }

    #[RunInSeparateProcess]
    public function testAnExplicitFalseIsHonouredEvenOverHttps(): void
    {
        $session = new SessionManager();

        $session->start(SessionConfig::fromArray(['secure' => false]), requestIsSecure: true);

        self::assertFalse(session_get_cookie_params()['secure']);
    }

    #[RunInSeparateProcess]
    public function testTheOtherCookieAttributesAreUnchanged(): void
    {
        $session = new SessionManager();

        $session->start(SessionConfig::fromArray([]), requestIsSecure: true);
        $params = session_get_cookie_params();

        self::assertTrue($params['httponly']);
        self::assertSame('Lax', $params['samesite']);
        self::assertSame('/', $params['path']);
        self::assertSame('', $params['domain'], 'the cookie stays host-only');
    }

    #[RunInSeparateProcess]
    public function testTheMiddlewareGivesAnHttpsRequestASecureSessionCookie(): void
    {
        $middleware = new \Zephyrus\Session\SessionMiddleware(SessionConfig::fromArray([]));

        $middleware->process(
            new \Zephyrus\Http\Request('GET', 'https://example.com/dashboard'),
            static fn (): \Zephyrus\Http\Response => \Zephyrus\Http\Response::text('ok'),
        );

        self::assertTrue(session_get_cookie_params()['secure']);
    }

    #[RunInSeparateProcess]
    public function testTheMiddlewareLeavesAPlainHttpRequestInsecure(): void
    {
        $middleware = new \Zephyrus\Session\SessionMiddleware(SessionConfig::fromArray([]));

        $middleware->process(
            new \Zephyrus\Http\Request('GET', 'http://localhost:8080/dashboard'),
            static fn (): \Zephyrus\Http\Response => \Zephyrus\Http\Response::text('ok'),
        );

        self::assertFalse(session_get_cookie_params()['secure']);
    }

    #[RunInSeparateProcess]
    public function testStartIsIdempotentWhenSessionAlreadyActive(): void
    {
        session_start();

        $session = new SessionManager();
        $config  = SessionConfig::fromArray([]);

        $session->start($config);

        self::assertSame(PHP_SESSION_ACTIVE, session_status());
    }

    #[RunInSeparateProcess]
    public function testSetWritesToSessionSuperglobal(): void
    {
        session_start();

        $session = new SessionManager();
        $session->set('role', 'admin');

        self::assertSame('admin', $_SESSION['role']);
    }

    #[RunInSeparateProcess]
    public function testGetReadsFromSessionSuperglobal(): void
    {
        session_start();
        $_SESSION['locale'] = 'fr';

        $session = new SessionManager();

        self::assertSame('fr', $session->get('locale'));
        self::assertNull($session->get('missing'));
        self::assertSame('en', $session->get('missing', 'en'));
    }

    #[RunInSeparateProcess]
    public function testHasChecksSessionSuperglobal(): void
    {
        session_start();
        $_SESSION['x'] = 42;

        $session = new SessionManager();

        self::assertTrue($session->has('x'));
        self::assertFalse($session->has('y'));
    }

    #[RunInSeparateProcess]
    public function testRemoveDeletesFromSessionSuperglobal(): void
    {
        session_start();
        $_SESSION['token'] = 'abc123';

        $session = new SessionManager();
        $session->remove('token');

        self::assertFalse(array_key_exists('token', $_SESSION));
    }

    #[RunInSeparateProcess]
    public function testAllReturnsSessionSuperglobal(): void
    {
        session_start();
        $_SESSION = ['a' => 1, 'b' => 2];

        $session = new SessionManager();

        self::assertSame(['a' => 1, 'b' => 2], $session->all());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function sameSiteProvider(): array
    {
        return ['strict' => ['Strict'], 'lax' => ['Lax'], 'none' => ['None']];
    }

    #[DataProvider('sameSiteProvider')]
    #[RunInSeparateProcess]
    public function testStartAppliesTheConfiguredSameSiteValue(string $sameSite): void
    {
        $session = new SessionManager();

        $session->start(SessionConfig::fromArray(['same_site' => $sameSite, 'secure' => true]));

        self::assertSame($sameSite, session_get_cookie_params()['samesite']);
    }

    #[RunInSeparateProcess]
    public function testStartAppliesTheConfiguredCookieNameAndLifetime(): void
    {
        $session = new SessionManager();

        $session->start(SessionConfig::fromArray(['name' => 'app_sid', 'lifetime' => 4321]));

        self::assertSame('app_sid', session_name());
        self::assertSame(4321, session_get_cookie_params()['lifetime']);
    }

    /**
     * @return array<string, array{?string, bool}>
     */
    public static function serverHttpsProvider(): array
    {
        return [
            'on'            => ['on', true],
            'a port number' => ['1', true],
            'off'           => ['off', false],
            'uppercase off' => ['OFF', false],
            'empty'         => ['', false],
            'absent'        => [null, false],
        ];
    }

    #[DataProvider('serverHttpsProvider')]
    #[RunInSeparateProcess]
    public function testTheSecureAttributeFollowsTheServerHttpsFlagWhenTheRequestSaysNothing(?string $https, bool $secure): void
    {
        unset($_SERVER['HTTPS']);
        if ($https !== null) {
            $_SERVER['HTTPS'] = $https;
        }

        (new SessionManager())->start(SessionConfig::fromArray([]));

        self::assertSame($secure, session_get_cookie_params()['secure']);
    }

    #[RunInSeparateProcess]
    public function testAHandlerSetInOverrideModeIsKeptButNeverRegisteredWithPhp(): void
    {
        $handler = new StrictModeAwareHandler();
        $session = new SessionManager([]);

        $session->setHandler($handler);

        self::assertSame($handler, $session->handler());
        self::assertSame('files', ini_get('session.save_handler'));
    }

    #[RunInSeparateProcess]
    public function testDestroyingAnOverrideSessionIgnoresTheStateOfPhpsOwnSession(): void
    {
        session_id('0123456789abcdef0123456789abcdef');
        $session = new SessionManager(['a' => 1]);

        $session->destroy();

        self::assertSame([], $session->all());
        self::assertSame('', $session->id());
    }

    #[RunInSeparateProcess]
    public function testPhpsWarningsAreSilencedDuringARefusedOperationAndTheCallersHandlerIsBack(): void
    {
        session_start();
        $session = new SessionManager();
        $seen = [];
        set_error_handler(static function (int $severity, string $message) use (&$seen): bool {
            $seen[] = $message;

            return true;
        });

        try {
            try {
                $session->setHandler(new StrictModeAwareHandler());
                self::fail('expected a refusal');
            } catch (SessionException $e) {
                self::assertSame([], $seen, 'the refusal must not leak the warning to the caller');
                self::assertSame(0, $e->getPrevious()?->getCode());
            }

            trigger_error('afterwards', E_USER_WARNING);
        } finally {
            restore_error_handler();
        }

        self::assertSame(['afterwards'], $seen);
    }

    #[RunInSeparateProcess]
    public function testStartingAnOverrideSessionNeverStartsPhpsOwnSession(): void
    {
        $session = new SessionManager([]);

        $session->start(SessionConfig::fromArray([]));

        self::assertSame(PHP_SESSION_NONE, session_status());
        self::assertNotSame('', $session->id());
    }

    #[RunInSeparateProcess]
    public function testARefusedOperationLeavesNothingInPhpsErrorLog(): void
    {
        $logFile = tempnam(sys_get_temp_dir(), 'zephyrus-session-log-');
        self::assertIsString($logFile);
        error_reporting(E_ALL);
        ini_set('log_errors', '1');
        ini_set('display_errors', '0');
        ini_set('error_log', $logFile);
        session_start();

        try {
            try {
                (new SessionManager())->setHandler(new StrictModeAwareHandler());
                self::fail('expected a refusal');
            } catch (SessionException) {
            }

            self::assertSame('', (string) file_get_contents($logFile));
        } finally {
            unlink($logFile);
        }
    }

    #[RunInSeparateProcess]
    public function testRegenerateDeletesTheOldSessionByDefault(): void
    {
        $handler = new RecordingDestroyHandler();
        $session = new SessionManager();
        $session->setHandler($handler);
        $session->start(SessionConfig::fromArray([]));

        $session->regenerate();

        self::assertSame(1, $handler->destroyCalls);
    }

    #[RunInSeparateProcess]
    public function testOutputAlreadySentChainsAWarningWithoutACode(): void
    {
        $session = new SessionManager();
        $this->sendOutputToBrowser();

        try {
            $session->start(SessionConfig::fromArray([]));
            self::fail('expected a refusal');
        } catch (SessionException $e) {
            self::assertSame(0, $e->getPrevious()?->getCode());
        }
    }

    #[RunInSeparateProcess]
    public function testStartThrowsWithoutAWarningOnceOutputIsSent(): void
    {
        $session = new SessionManager();
        $this->sendOutputToBrowser();

        $warnings = [];
        set_error_handler(static function (int $severity, string $message) use (&$warnings): bool {
            $warnings[] = $message;

            return true;
        });
        $thrown = null;
        try {
            $session->start(SessionConfig::fromArray([]));
        } catch (SessionException $exception) {
            $thrown = $exception;
        } finally {
            restore_error_handler();
        }

        self::assertInstanceOf(SessionException::class, $thrown);
        self::assertSame([], $warnings);
        self::assertSame(PHP_SESSION_NONE, session_status());
        self::assertStringContainsString('output has already been sent', $thrown->getMessage());
        self::assertStringContainsString('cookie', $thrown->getMessage());
        self::assertStringNotContainsString(__FILE__, $thrown->getMessage());
        self::assertStringContainsString('headers', (string) $thrown->phpReason());
        self::assertInstanceOf(\ErrorException::class, $thrown->getPrevious());
    }

    #[RunInSeparateProcess]
    public function testStartMessageNamesAHandlerThatCouldNotOpenOrReadTheSession(): void
    {
        $session = new SessionManager();
        $session->setHandler(new ReadRefusingHandler());

        $thrown = null;
        try {
            $session->start(SessionConfig::fromArray([]));
        } catch (SessionException $exception) {
            $thrown = $exception;
        }

        self::assertInstanceOf(SessionException::class, $thrown);
        self::assertStringContainsString('open or read', $thrown->getMessage());
        self::assertStringContainsString('output', $thrown->getMessage());
    }

    #[RunInSeparateProcess]
    public function testDestroyEmptiesRealSessionAndClosesIt(): void
    {
        session_start();
        $_SESSION = ['data' => 'here'];

        $session = new SessionManager();
        $session->destroy();

        self::assertSame(PHP_SESSION_NONE, session_status());
    }

    #[RunInSeparateProcess]
    public function testDestroyIsNoOpWhenNoSessionActive(): void
    {
        $session = new SessionManager();

        $session->destroy();

        self::assertSame(PHP_SESSION_NONE, session_status());
    }

    #[RunInSeparateProcess]
    public function testDestroyIsIdempotentOnceTheSessionIsDestroyed(): void
    {
        session_start();

        $session = new SessionManager();
        $session->destroy();
        $session->destroy();

        self::assertSame(PHP_SESSION_NONE, session_status());
    }

    #[RunInSeparateProcess]
    public function testRemovingAnAbsentKeyAfterDestroyIsASilentNoOp(): void
    {
        session_start();
        $_SESSION = ['user' => 'alice'];

        $session = new SessionManager();
        $session->destroy();
        $session->remove('user');

        self::assertSame([], $session->all());
        self::assertSame(PHP_SESSION_NONE, session_status());
    }

    #[RunInSeparateProcess]
    public function testDestroyThrowsWhenTheSessionIsClosedButStillHasAnId(): void
    {
        $handler = new RecordingDestroyHandler();
        $session = new SessionManager();
        $session->setHandler($handler);
        $session->start(SessionConfig::fromArray([]));
        $session->set('user', 7);
        session_write_close();

        $this->expectException(SessionException::class);

        try {
            $session->destroy();
        } finally {
            self::assertSame(0, $handler->destroyCalls, 'the stored session must not be touched');
        }
    }

    #[RunInSeparateProcess]
    public function testRegenerateRotatesSessionIdWhenActive(): void
    {
        session_start();
        $before = session_id();

        $session = new SessionManager();
        $session->regenerate();

        self::assertSame(PHP_SESSION_ACTIVE, session_status());
        self::assertNotSame('', session_id());
        self::assertNotSame($before, session_id());
    }

    #[RunInSeparateProcess]
    public function testRegenerateThrowsWhenNoSessionIsActive(): void
    {
        $session = new SessionManager();

        $this->expectException(SessionException::class);

        $session->regenerate();
    }

    #[RunInSeparateProcess]
    public function testRegenerateThrowsWhenTheSaveHandlerRefusesToDestroyTheOldSession(): void
    {
        $session = new SessionManager();
        $session->setHandler(new DestroyRefusingHandler());
        $session->start(SessionConfig::fromArray([]));

        $this->expectException(SessionException::class);

        $session->regenerate(true);
    }

    #[RunInSeparateProcess]
    public function testRegenerateMessageNamesAHandlerThatRefusesToWrite(): void
    {
        $session = new SessionManager();
        $session->setHandler(new WriteRefusingHandler());
        $session->start(SessionConfig::fromArray([]));

        $thrown = null;
        try {
            $session->regenerate(false);
        } catch (SessionException $exception) {
            $thrown = $exception;
        }

        self::assertInstanceOf(SessionException::class, $thrown);
        self::assertStringContainsString('write', $thrown->getMessage());
        self::assertStringContainsString('stored session may have been destroyed', $thrown->getMessage());
        self::assertStringContainsString('destroy', $thrown->getMessage());
        self::assertStringContainsString('output', $thrown->getMessage());
    }

    #[RunInSeparateProcess]
    public function testRegenerateThrowsWhenOutputHasAlreadyBeenSent(): void
    {
        $session = new SessionManager();
        $session->start(SessionConfig::fromArray([]));
        $before = session_id();
        $this->sendOutputToBrowser();

        $thrown = null;
        try {
            $session->regenerate();
        } catch (SessionException $exception) {
            $thrown = $exception;
        }

        self::assertInstanceOf(SessionException::class, $thrown);
        self::assertSame($before, session_id(), 'the id must not change when PHP refused');
    }

    #[RunInSeparateProcess]
    public function testRegenerateKeepsPhpReasonOffTheMessageButExposesIt(): void
    {
        $session = new SessionManager();
        $session->start(SessionConfig::fromArray([]));
        $this->sendOutputToBrowser();

        $thrown = null;
        try {
            $session->regenerate();
        } catch (SessionException $exception) {
            $thrown = $exception;
        }

        self::assertInstanceOf(SessionException::class, $thrown);
        self::assertStringContainsString('headers', (string) $thrown->phpReason());
        self::assertStringNotContainsString('headers', $thrown->getMessage());
        self::assertInstanceOf(\ErrorException::class, $thrown->getPrevious());
        self::assertSame(E_WARNING, $thrown->getPrevious()->getSeverity());
        self::assertStringNotContainsString(__FILE__, $thrown->getMessage());
    }

    #[RunInSeparateProcess]
    public function testDestroyThrowsWhenTheSaveHandlerRefusesToDestroy(): void
    {
        $session = new SessionManager();
        $session->setHandler(new DestroyRefusingHandler());
        $session->start(SessionConfig::fromArray([]));

        $this->expectException(SessionException::class);

        $session->destroy();
    }

    /** Declared at run time: PHP 8.6 warns on a handler class without validateId(), and only that warning may show. */
    private function strictModeBlindHandler(): \SessionHandlerInterface
    {
        $warnings = [];
        set_error_handler(static function (int $errno, string $message) use (&$warnings): bool {
            $warnings[] = $message;

            return true;
        }, E_WARNING);

        try {
            $handler = new class implements \SessionHandlerInterface, \SessionIdInterface {
                public function open(string $path, string $name): bool { return true; }
                public function close(): bool { return true; }
                public function read(string $id): string|false { return ''; }
                public function write(string $id, string $data): bool { return true; }
                public function destroy(string $id): bool { return true; }
                public function gc(int $maxLifetime): int|false { return 0; }
                public function create_sid(): string { return bin2hex(random_bytes(16)); }
            };
        } finally {
            restore_error_handler();
        }

        if (PHP_VERSION_ID >= 80600) {
            self::assertCount(1, $warnings);
            self::assertStringContainsString('validateId()', $warnings[0]);
        } else {
            self::assertSame([], $warnings);
        }

        return $handler;
    }

    /** The buffers are reopened because PHPUnit flags a test that closes one. */
    private function sendOutputToBrowser(): void
    {
        $levels = ob_get_level();
        ob_start();
        echo 'output';
        while (ob_get_level() > 0) {
            ob_end_flush();
        }
        while (ob_get_level() < $levels) {
            ob_start();
        }
    }
}

final class DestroyRefusingHandler implements \SessionHandlerInterface, \SessionIdInterface
{
    public function open(string $path, string $name): bool { return true; }
    public function close(): bool { return true; }
    public function read(string $id): string|false { return ''; }
    public function write(string $id, string $data): bool { return true; }
    public function destroy(string $id): bool { return false; }
    public function gc(int $maxLifetime): int|false { return 0; }
    public function create_sid(): string { return bin2hex(random_bytes(16)); }
    public function validateId(string $id): bool { return false; }
}

final class StrictModeAwareHandler implements
    \SessionHandlerInterface,
    \SessionIdInterface,
    \SessionUpdateTimestampHandlerInterface
{
    public function open(string $path, string $name): bool { return true; }
    public function close(): bool { return true; }
    public function read(string $id): string|false { return ''; }
    public function write(string $id, string $data): bool { return true; }
    public function destroy(string $id): bool { return true; }
    public function gc(int $maxLifetime): int|false { return 0; }
    public function create_sid(): string { return bin2hex(random_bytes(16)); }
    public function validateId(string $id): bool { return false; }
    public function updateTimestamp(string $id, string $data): bool { return true; }
}

final class PlainValidateIdHandler implements \SessionHandlerInterface, \SessionIdInterface
{
    public function open(string $path, string $name): bool { return true; }
    public function close(): bool { return true; }
    public function read(string $id): string|false { return ''; }
    public function write(string $id, string $data): bool { return true; }
    public function destroy(string $id): bool { return true; }
    public function gc(int $maxLifetime): int|false { return 0; }
    public function create_sid(): string { return bin2hex(random_bytes(16)); }
    public function validateId(string $id): bool { return false; }
}

final class RecordingDestroyHandler implements \SessionHandlerInterface, \SessionIdInterface
{
    public int $destroyCalls = 0;

    public function open(string $path, string $name): bool { return true; }
    public function close(): bool { return true; }
    public function read(string $id): string|false { return ''; }
    public function write(string $id, string $data): bool { return true; }

    public function destroy(string $id): bool
    {
        ++$this->destroyCalls;

        return true;
    }

    public function gc(int $maxLifetime): int|false { return 0; }
    public function create_sid(): string { return bin2hex(random_bytes(16)); }
    public function validateId(string $id): bool { return false; }
}

final class WriteRefusingHandler implements \SessionHandlerInterface, \SessionIdInterface
{
    public function open(string $path, string $name): bool { return true; }
    public function close(): bool { return true; }
    public function read(string $id): string|false { return ''; }
    public function write(string $id, string $data): bool { return false; }
    public function destroy(string $id): bool { return true; }
    public function gc(int $maxLifetime): int|false { return 0; }
    public function create_sid(): string { return bin2hex(random_bytes(16)); }
    public function validateId(string $id): bool { return false; }
}

final class ReadRefusingHandler implements \SessionHandlerInterface, \SessionIdInterface
{
    public function open(string $path, string $name): bool { return true; }
    public function close(): bool { return true; }
    public function read(string $id): string|false { return false; }
    public function write(string $id, string $data): bool { return true; }
    public function destroy(string $id): bool { return true; }
    public function gc(int $maxLifetime): int|false { return 0; }
    public function create_sid(): string { return bin2hex(random_bytes(16)); }
    public function validateId(string $id): bool { return false; }
}
