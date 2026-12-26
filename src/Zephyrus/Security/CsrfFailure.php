<?php

declare(strict_types=1);

namespace Zephyrus\Security;

/** Why CsrfMiddleware refused a request, passed to its $onFailure callback. */
enum CsrfFailure: string
{
    case TokenMissing = 'token_missing';

    /** Forged, from another session, or the session's token was lost or rotated. */
    case TokenInvalid = 'token_invalid';
}
