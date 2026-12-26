<?php

declare(strict_types=1);

namespace Zephyrus\Security;

/** Generates, stores and checks the CSRF token; SessionCsrfTokenManager keeps it in the session. */
interface CsrfTokenManagerInterface
{
    /** Returns the current token, the same until it is rotated: at least 128 bits from a secure random source. */
    public function getToken(): string;

    /** Whether $submitted is the current token; an implementation must compare in constant time, with hash_equals(). */
    public function isTokenValid(#[\SensitiveParameter] string $submitted): bool;
}
