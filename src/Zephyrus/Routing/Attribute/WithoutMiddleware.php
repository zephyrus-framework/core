<?php

declare(strict_types=1);

namespace Zephyrus\Routing\Attribute;

use Attribute;

/**
 * Skips a global middleware on the routes of a controller class, its subclasses included, or of a method.
 *
 * A parent class or an interface skips every global middleware that is an instance of it.
 * ForceHttps, AllowedHosts, Csrf, MaxBodySize, SecureHeaders, ContentSecurityPolicy and their parents are refused.
 */
#[Attribute(Attribute::TARGET_CLASS | Attribute::TARGET_METHOD | Attribute::IS_REPEATABLE)]
final class WithoutMiddleware
{
    public readonly string $middleware;

    /** @param class-string $middleware A class or interface of a global middleware. */
    public function __construct(string $middleware)
    {
        $this->middleware = $middleware;
    }
}
