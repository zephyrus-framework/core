<?php

declare(strict_types=1);

namespace Zephyrus\Core;

use Zephyrus\Event\Event;
use Zephyrus\Http\Request;

/**
 * Base class of the kernel lifecycle events, carrying the request being handled.
 *
 * Order: RequestEvent before routing, ExceptionEvent each time a throwable becomes an error response, then
 * ResponseEvent for every response handle() returns.
 */
abstract class KernelEvent extends Event
{
    public function __construct(
        private readonly Request $request,
    ) {
    }

    public function getRequest(): Request
    {
        return $this->request;
    }
}
