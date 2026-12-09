<?php

declare(strict_types=1);

namespace Zephyrus\Tests\Fixtures\Middlewares;

use Zephyrus\Http\MiddlewareInterface;
use Zephyrus\Http\Request;
use Zephyrus\Http\Response;

final class NeverLoadedMiddleware implements MiddlewareInterface
{
    public function process(Request $request, callable $next): Response
    {
        return $next($request);
    }
}
