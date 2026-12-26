<?php

declare(strict_types=1);

namespace Zephyrus\Security;

use Zephyrus\Http\Request;

/** Decides whether a request may proceed; AuthGuardMiddleware answers a refusal, with a 401 by default. */
interface AuthGuardInterface
{
    public function isAuthorized(Request $request): bool;
}
