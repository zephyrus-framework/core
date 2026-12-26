<?php

declare(strict_types=1);

namespace Zephyrus\Http;

/** Wraps the rest of the pipeline: calls $next, or answers in its place. */
interface MiddlewareInterface
{
    /**
     * @param callable(Request): Response $next
     */
    public function process(Request $request, callable $next): Response;
}
