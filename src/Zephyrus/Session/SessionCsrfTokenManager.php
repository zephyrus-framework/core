<?php

declare(strict_types=1);

namespace Zephyrus\Session;

use Zephyrus\Security\CsrfTokenManagerInterface;

/**
 * CSRF synchronizer token kept in the session.
 *
 * Call regenerate() with SessionManager::regenerate() after a login or a privilege change.
 * A refused token is forged, or the session is gone, or another sign-in rotated it.
 */
final class SessionCsrfTokenManager implements CsrfTokenManagerInterface
{
    public function __construct(
        private readonly SessionManager $session,
        private readonly string $sessionKey = '_csrf_token',
    ) {
        if ($this->sessionKey === '') {
            throw SessionException::invalidKey($this->sessionKey);
        }
    }

    /**
     * Returns the session's token, minting a 64-character hex one when none is usable.
     *
     * @throws SessionException when a new token must be stored and no session is active.
     */
    public function getToken(): string
    {
        $stored = $this->storedToken();

        if ($stored !== null) {
            return $stored;
        }

        $token = bin2hex(random_bytes(32));
        $this->session->set($this->sessionKey, $token);

        return $token;
    }

    /** Compares in constant time; an empty or missing token is refused, and none is minted. */
    public function isTokenValid(#[\SensitiveParameter] string $submitted): bool
    {
        // hash_equals('', '') is true: empty values are refused before it.
        if ($submitted === '') {
            return false;
        }

        $stored = $this->storedToken();

        if ($stored === null) {
            return false;
        }

        return hash_equals($stored, $submitted);
    }

    private function storedToken(): ?string
    {
        $stored = $this->session->get($this->sessionKey);

        return is_string($stored) && $stored !== '' ? $stored : null;
    }

    /**
     * Discards the token, so the next getToken() mints a new one.
     *
     * @throws SessionException when no session is active, unless the session was read and holds no token.
     */
    public function regenerate(): void
    {
        $this->session->remove($this->sessionKey);
    }
}
