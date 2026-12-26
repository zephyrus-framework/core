<?php

declare(strict_types=1);

namespace Zephyrus\Tests\Unit\Session;

use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Zephyrus\Security\CsrfTokenManagerInterface;
use Zephyrus\Session\SessionCsrfTokenManager;
use Zephyrus\Session\SessionException;
use Zephyrus\Session\SessionManager;
use Zephyrus\Tests\Support\IsolatedSessionSavePath;

final class SessionCsrfTokenManagerTest extends TestCase
{
    use IsolatedSessionSavePath;

    protected function tearDown(): void
    {
        unset($_SESSION);
    }

    private function makeManager(?string $sessionKey = null): SessionCsrfTokenManager
    {
        $session = new SessionManager([]);
        $args    = [$session];

        if ($sessionKey !== null) {
            $args[] = $sessionKey;
        }

        return new SessionCsrfTokenManager(...$args);
    }

    private function makeManagerWithSession(SessionManager $session, ?string $key = null): SessionCsrfTokenManager
    {
        return $key !== null
            ? new SessionCsrfTokenManager($session, $key)
            : new SessionCsrfTokenManager($session);
    }

    public function testGetTokenThrowsWhenNoSessionIsStarted(): void
    {
        $manager = new SessionCsrfTokenManager(new SessionManager());

        $this->expectException(SessionException::class);
        $this->expectExceptionMessageMatches('/^Cannot write "_csrf_token" to the session: no session is active\./');

        $manager->getToken();
    }

    public function testRegenerateThrowsBeforeTheSessionIsReadSoTheOldTokenIsNotKept(): void
    {
        $manager = new SessionCsrfTokenManager(new SessionManager());

        try {
            $manager->regenerate();
            self::fail('Rotating the token before the session is started must throw.');
        } catch (SessionException $exception) {
            self::assertSame(
                'Cannot write "_csrf_token" to the session: no session is active. Run SessionMiddleware on this route, '
                . 'or call start(); in a test, pass an array to new SessionManager([]).',
                $exception->getMessage(),
            );
        }
    }

    public function testRegeneratePassesWhenTheSessionWasReadAndHoldsNoToken(): void
    {
        $_SESSION = [];

        $manager = new SessionCsrfTokenManager(new SessionManager());
        $manager->regenerate();

        self::assertSame([], $_SESSION);
    }

    #[RunInSeparateProcess]
    public function testRegenerateIsSilentAfterTheRealSessionIsDestroyed(): void
    {
        $this->useIsolatedSessionSavePath();

        try {
            session_start();
            $session = new SessionManager();
            $manager = new SessionCsrfTokenManager($session);
            $manager->getToken();

            $session->destroy();
            $manager->regenerate();

            self::assertFalse($session->has('_csrf_token'));
            self::assertSame(PHP_SESSION_NONE, session_status());
        } finally {
            $this->removeIsolatedSessionSavePath();
        }
    }

    public function testImplementsCsrfTokenManagerInterface(): void
    {
        self::assertInstanceOf(CsrfTokenManagerInterface::class, $this->makeManager());
    }

    public function testGetTokenReturnsNonEmptyString(): void
    {
        $manager = $this->makeManager();

        self::assertNotEmpty($manager->getToken());
    }

    public function testGetTokenReturns64CharHexString(): void
    {
        $manager = $this->makeManager();
        $token   = $manager->getToken();

        self::assertSame(64, strlen($token));
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $token);
    }

    public function testGetTokenReturnsSameValueOnSubsequentCalls(): void
    {
        $manager = $this->makeManager();
        $first   = $manager->getToken();
        $second  = $manager->getToken();

        self::assertSame($first, $second);
    }

    public function testIsTokenValidReturnsTrueForCorrectToken(): void
    {
        $manager = $this->makeManager();
        $token   = $manager->getToken();

        self::assertTrue($manager->isTokenValid($token));
    }

    public function testIsTokenValidReturnsFalseForWrongToken(): void
    {
        $manager = $this->makeManager();
        $manager->getToken();

        self::assertFalse($manager->isTokenValid('wrong-token'));
    }

    public function testIsTokenValidReturnsFalseForEmptyString(): void
    {
        $manager = $this->makeManager();
        $manager->getToken();

        self::assertFalse($manager->isTokenValid(''));
    }

    public function testIsTokenValidReturnsFalseWhenNoTokenGenerated(): void
    {
        $manager = $this->makeManager();

        self::assertFalse($manager->isTokenValid('anything'));
    }

    public function testIsTokenValidReturnsFalseForPartialTokenMatch(): void
    {
        $manager = $this->makeManager();
        $token   = $manager->getToken();

        self::assertFalse($manager->isTokenValid(substr($token, 0, 32)));
    }

    public function testRegenerateDiscardsPreviousToken(): void
    {
        $manager = $this->makeManager();
        $first   = $manager->getToken();

        $manager->regenerate();
        $second = $manager->getToken();

        self::assertNotSame($first, $second);
    }

    public function testRegenerateInvalidatesPreviousToken(): void
    {
        $manager = $this->makeManager();
        $old     = $manager->getToken();

        $manager->regenerate();

        self::assertFalse($manager->isTokenValid($old));
    }

    public function testNewTokenIsValidAfterRegenerate(): void
    {
        $manager = $this->makeManager();
        $manager->getToken();
        $manager->regenerate();

        $newToken = $manager->getToken();

        self::assertTrue($manager->isTokenValid($newToken));
    }

    public function testCustomSessionKeyStoresTokenUnderThatKey(): void
    {
        $session = new SessionManager([]);
        $manager = $this->makeManagerWithSession($session, 'my_csrf');

        $token = $manager->getToken();

        self::assertSame($token, $session->get('my_csrf'));
    }

    public function testDefaultSessionKeyIsUnderscoredCsrfToken(): void
    {
        $session = new SessionManager([]);
        $manager = $this->makeManagerWithSession($session);

        $token = $manager->getToken();

        self::assertSame($token, $session->get('_csrf_token'));
    }

    public function testTwoManagersWithDifferentKeysDoNotInterfere(): void
    {
        $session  = new SessionManager([]);
        $manager1 = new SessionCsrfTokenManager($session, 'csrf_a');
        $manager2 = new SessionCsrfTokenManager($session, 'csrf_b');

        $token1 = $manager1->getToken();
        $token2 = $manager2->getToken();

        self::assertTrue($manager1->isTokenValid($token1));
        self::assertTrue($manager2->isTokenValid($token2));

        self::assertFalse($manager1->isTokenValid($token2));
        self::assertFalse($manager2->isTokenValid($token1));
    }

    public function testTokenPersistedInSessionIsReusedByAnotherManagerInstance(): void
    {
        $session  = new SessionManager([]);
        $manager1 = new SessionCsrfTokenManager($session);
        $token    = $manager1->getToken();

        $manager2 = new SessionCsrfTokenManager($session);

        self::assertSame($token, $manager2->getToken());
        self::assertTrue($manager2->isTokenValid($token));
    }

    public function testGetTokenUsesPreExistingSessionValue(): void
    {
        $session = new SessionManager(['_csrf_token' => 'pre-seeded-token-abc123']);
        $manager = new SessionCsrfTokenManager($session);

        self::assertSame('pre-seeded-token-abc123', $manager->getToken());
    }

    public function testAnEmptyStoredTokenDoesNotValidateAnEmptySubmission(): void
    {
        $manager = new SessionCsrfTokenManager(new SessionManager(['_csrf_token' => '']));

        self::assertFalse($manager->isTokenValid(''));
    }

    public function testANullStoredTokenDoesNotValidateAnEmptySubmission(): void
    {
        $manager = new SessionCsrfTokenManager(new SessionManager(['_csrf_token' => null]));

        self::assertFalse($manager->isTokenValid(''));
    }

    public function testAnUnusableStoredTokenIsReplacedRatherThanServed(): void
    {
        $session = new SessionManager(['_csrf_token' => '']);
        $manager = new SessionCsrfTokenManager($session);

        $token = $manager->getToken();

        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $token);
        self::assertSame($token, $session->get('_csrf_token'));
    }

    public function testANonStringStoredTokenIsReplacedRatherThanServed(): void
    {
        $manager = new SessionCsrfTokenManager(new SessionManager(['_csrf_token' => 12345]));

        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $manager->getToken());
        self::assertFalse($manager->isTokenValid('12345'));
    }

    public function testAFailedValidationDoesNotMintAToken(): void
    {
        $session = new SessionManager([]);
        $manager = new SessionCsrfTokenManager($session);

        self::assertFalse($manager->isTokenValid('anything'));
        self::assertFalse($session->has('_csrf_token'));
    }

    public function testEmptyCustomSessionKeyThrowsSessionException(): void
    {
        $session = new SessionManager([]);

        $this->expectException(SessionException::class);
        $this->expectExceptionMessage('Session key must be a non-empty string.');

        new SessionCsrfTokenManager($session, '');
    }
}
