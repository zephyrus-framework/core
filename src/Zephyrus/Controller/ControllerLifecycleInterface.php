<?php

declare(strict_types=1);

namespace Zephyrus\Controller;

use Zephyrus\Http\Request;
use Zephyrus\Http\Response;

/**
 * Optional hooks around a controller's handler method, called by HandlerResolver: before(), handler, after().
 *
 * A Response returned by before() is sent as is, skipping the handler and after().
 * An exception thrown by the handler also skips after().
 */
interface ControllerLifecycleInterface
{
    /**
     * Return a Response to halt dispatch, or null to invoke the handler.
     */
    public function before(Request $request): ?Response;

    /**
     * Return the handler's Response, possibly modified.
     */
    public function after(Request $request, Response $response): Response;
}
