<?php

declare(strict_types=1);

namespace Zephyrus\Tests\Unit\Session;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Zephyrus\Session\SessionException;
use Zephyrus\Session\SessionManager;

final class SessionManagerTest extends TestCase
{
    protected function tearDown(): void
    {
        unset($_SESSION);
    }

    private function makeSession(array $initial = []): SessionManager
    {
        return new SessionManager($initial);
    }

    public function testIsStartedReturnsTrueWithOverrideStorage(): void
    {
        $session = $this->makeSession();

        self::assertTrue($session->isStarted());
    }

    public function testSetAndGetReturnsStoredValue(): void
    {
        $session = $this->makeSession();
        $session->set('user', 'alice');

        self::assertSame('alice', $session->get('user'));
    }

    public function testGetReturnsDefaultWhenKeyAbsent(): void
    {
        $session = $this->makeSession();

        self::assertNull($session->get('missing'));
        self::assertSame('default', $session->get('missing', 'default'));
    }

    public function testSetOverwritesExistingValue(): void
    {
        $session = $this->makeSession(['counter' => 1]);
        $session->set('counter', 99);

        self::assertSame(99, $session->get('counter'));
    }

    public function testInitialStorageValuesAreAccessible(): void
    {
        $session = $this->makeSession(['role' => 'admin', 'locale' => 'en']);

        self::assertSame('admin', $session->get('role'));
        self::assertSame('en', $session->get('locale'));
    }

    public function testHasReturnsTrueForExistingKey(): void
    {
        $session = $this->makeSession(['x' => 42]);

        self::assertTrue($session->has('x'));
    }

    public function testHasReturnsFalseForMissingKey(): void
    {
        $session = $this->makeSession();

        self::assertFalse($session->has('x'));
    }

    public function testHasReturnsTrueForNullValue(): void
    {
        $session = $this->makeSession();
        $session->set('nullable', null);

        self::assertTrue($session->has('nullable'));
    }

    public function testRemoveDeletesExistingKey(): void
    {
        $session = $this->makeSession(['token' => 'abc']);
        $session->remove('token');

        self::assertFalse($session->has('token'));
    }

    public function testRemoveIsNoOpForMissingKey(): void
    {
        $session = $this->makeSession();

        $session->remove('non_existent');

        self::assertFalse($session->has('non_existent'));
    }

    public function testAllReturnsEmptyArrayWhenNoData(): void
    {
        $session = $this->makeSession();

        self::assertSame([], $session->all());
    }

    public function testAllReturnsAllStoredData(): void
    {
        $session = $this->makeSession(['a' => 1, 'b' => 2]);
        $session->set('c', 3);

        self::assertSame(['a' => 1, 'b' => 2, 'c' => 3], $session->all());
    }

    public function testFlashReturnsValueAndRemovesKey(): void
    {
        $session = $this->makeSession(['notice' => 'Saved!']);

        $value = $session->flash('notice');

        self::assertSame('Saved!', $value);
        self::assertFalse($session->has('notice'));
    }

    public function testFlashReturnsDefaultWhenKeyMissing(): void
    {
        $session = $this->makeSession();

        self::assertNull($session->flash('missing'));
        self::assertSame('fallback', $session->flash('missing', 'fallback'));
    }

    public function testFlashDoesNotAffectOtherKeys(): void
    {
        $session = $this->makeSession(['notice' => 'ok', 'user' => 'alice']);
        $session->flash('notice');

        self::assertSame('alice', $session->get('user'));
    }

    public function testDestroyEmptiesOverrideStorage(): void
    {
        $session = $this->makeSession(['a' => 1, 'b' => 2]);
        $session->destroy();

        self::assertSame([], $session->all());
        self::assertTrue($session->isStarted());
    }

    public function testRegenerateRotatesTheSimulatedIdInOverrideModeAndKeepsTheData(): void
    {
        $session = $this->makeSession(['key' => 'value']);
        $before  = $session->id();

        $session->regenerate();

        self::assertNotSame($before, $session->id(), 'the id must actually rotate');
        self::assertNotSame('', $session->id());
        self::assertSame('value', $session->get('key'), 'regeneration keeps the data, like session_regenerate_id()');
    }

    public function testOverrideModeExposesASimulatedSessionId(): void
    {
        $session = $this->makeSession();

        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $session->id());
    }

    public function testTwoOverrideSessionsDoNotShareAnId(): void
    {
        self::assertNotSame($this->makeSession()->id(), $this->makeSession()->id());
    }

    public function testDestroyClearsTheSimulatedIdInOverrideMode(): void
    {
        $session = $this->makeSession(['a' => 1]);
        $session->destroy();

        self::assertSame('', $session->id());
    }

    public function testStartMintsASimulatedIdAgainAfterDestroy(): void
    {
        $session = $this->makeSession();
        $session->destroy();

        $session->start(\Zephyrus\Core\Config\SessionConfig::fromArray([]));

        self::assertNotSame('', $session->id());
    }

    public function testSetHandlerRecordsTheHandlerInOverrideModeWithoutRegisteringIt(): void
    {
        $session = $this->makeSession();
        $handler = new OverrideModeHandler();

        $statusBefore = session_status();
        $session->setHandler($handler);

        self::assertSame($handler, $session->handler());
        self::assertSame($statusBefore, session_status(), 'no real session may have been opened');
    }

    public function testStartIsNoOpInOverrideMode(): void
    {
        $session = $this->makeSession();

        $config = \Zephyrus\Core\Config\SessionConfig::fromArray([]);
        $session->start($config);

        self::assertTrue($session->isStarted());
    }

    public function testStoresAndReturnsDifferentTypes(): void
    {
        $session = $this->makeSession();
        $session->set('int',   42);
        $session->set('float', 3.14);
        $session->set('bool',  true);
        $session->set('array', [1, 2, 3]);
        $session->set('null',  null);

        self::assertSame(42,        $session->get('int'));
        self::assertSame(3.14,      $session->get('float'));
        self::assertTrue($session->get('bool'));
        self::assertSame([1, 2, 3], $session->get('array'));
        self::assertNull($session->get('null'));
    }

    public function testEmptySessionKeyThrowsConsistentSessionException(): void
    {
        $session = $this->makeSession();

        $this->expectException(SessionException::class);
        $this->expectExceptionMessage('Session key must be a non-empty string.');

        $session->set('', 'value');
    }

    /**
     * @return array<string, array{callable(SessionManager): mixed}>
     */
    public static function keyedAccessProvider(): array
    {
        return [
            'get'    => [static fn (SessionManager $session): mixed => $session->get('')],
            'has'    => [static fn (SessionManager $session): mixed => $session->has('')],
            'remove' => [static fn (SessionManager $session): mixed => $session->remove('')],
            'set'    => [static fn (SessionManager $session): mixed => $session->set('', 1)],
        ];
    }

    /**
     * @param callable(SessionManager): mixed $access
     */
    #[DataProvider('keyedAccessProvider')]
    public function testEveryKeyedAccessRefusesAnEmptyKey(callable $access): void
    {
        try {
            $access($this->makeSession(['a' => 1]));
            self::fail('expected a refusal');
        } catch (SessionException $e) {
            self::assertSame('Session key must be a non-empty string. Got "".', $e->getMessage());
        }
    }

    public function testSetThrowsWhenNoSessionIsStarted(): void
    {
        $session = new SessionManager();

        $this->expectException(SessionException::class);
        $this->expectExceptionMessageMatches('/^Cannot write "user" to the session: no session is active\./');

        $session->set('user', 'alice');
    }

    public function testRemoveOfAbsentKeyThrowsWhenTheSessionWasNeverRead(): void
    {
        $session = new SessionManager();

        try {
            $session->remove('user');
            self::fail('Removing a key before the session is read must throw without an active session.');
        } catch (SessionException $exception) {
            self::assertSame(
                'Cannot write "user" to the session: no session is active. Run SessionMiddleware on this route, '
                . 'or call start(); in a test, pass an array to new SessionManager([]).',
                $exception->getMessage(),
            );
        }
    }

    public function testRemoveOfAbsentKeyPassesWhenTheSessionWasRead(): void
    {
        $_SESSION = [];

        $session = new SessionManager();
        $session->remove('user');

        self::assertFalse($session->has('user'));
    }

    public function testRemoveOfPresentKeyThrowsWithoutActiveSession(): void
    {
        $_SESSION = ['user' => 'alice'];

        try {
            $session = new SessionManager();

            try {
                $session->remove('user');
                self::fail('Removing a present key without an active session must throw.');
            } catch (SessionException $exception) {
                self::assertSame(
                    'Cannot write "user" to the session: no session is active. Run SessionMiddleware on this route, '
                    . 'or call start(); in a test, pass an array to new SessionManager([]).',
                    $exception->getMessage(),
                );
            }
        } finally {
            unset($_SESSION);
        }
    }

    public function testRemoveOfPresentNullKeyThrowsWithoutActiveSession(): void
    {
        $_SESSION = ['k' => null];

        $session = new SessionManager();

        try {
            $session->remove('k');
            self::fail('A present key holding null is still present and must throw without an active session.');
        } catch (SessionException $exception) {
            self::assertSame(
                'Cannot write "k" to the session: no session is active. Run SessionMiddleware on this route, '
                . 'or call start(); in a test, pass an array to new SessionManager([]).',
                $exception->getMessage(),
            );
        }
    }

    public function testRefusalEscapesControlBytesInTheKey(): void
    {
        $_SESSION = ["k\r\nX" => 'value'];

        $session = new SessionManager();

        try {
            $session->remove("k\r\nX");
            self::fail('Removing a present key without an active session must throw.');
        } catch (SessionException $exception) {
            self::assertSame(
                'Cannot write "k\\r\\nX" to the session: no session is active. Run SessionMiddleware on this route, '
                . 'or call start(); in a test, pass an array to new SessionManager([]).',
                $exception->getMessage(),
            );
        }
    }

    public function testFlashReadPassesWithoutActiveSession(): void
    {
        $session = new SessionManager();

        self::assertSame('fallback', $session->flash('notice', 'fallback'));
    }

    public function testFlashOfPresentKeyThrowsWithoutActiveSession(): void
    {
        $_SESSION = ['notice' => 'saved'];

        try {
            $session = new SessionManager();

            $this->expectException(SessionException::class);
            $this->expectExceptionMessageMatches('/^Cannot write "notice" to the session: no session is active\./');

            $session->flash('notice');
        } finally {
            unset($_SESSION);
        }
    }

    public function testSetRefusalNamesTheKeyAndTheFix(): void
    {
        $session = new SessionManager();

        try {
            $session->set('user', 'alice');
            self::fail('Writing without an active session must throw.');
        } catch (SessionException $exception) {
            self::assertSame(
                'Cannot write "user" to the session: no session is active. Run SessionMiddleware on this route, '
                . 'or call start(); in a test, pass an array to new SessionManager([]).',
                $exception->getMessage(),
            );
        }
    }

    public function testRegenerateRefusalDoesNotNameAKey(): void
    {
        $session = new SessionManager();

        $this->expectException(SessionException::class);
        $this->expectExceptionMessageMatches('/^Cannot regenerate the session id: no session is active\./');

        $session->regenerate();
    }

    public function testGetReturnsDefaultWhenNoSessionIsStarted(): void
    {
        $session = new SessionManager();

        self::assertSame('fallback', $session->get('user', 'fallback'));
        self::assertFalse($session->has('user'));
    }
}

final class OverrideModeHandler implements \SessionHandlerInterface, \SessionIdInterface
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
