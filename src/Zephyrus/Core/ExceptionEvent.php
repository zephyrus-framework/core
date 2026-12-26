<?php

declare(strict_types=1);

namespace Zephyrus\Core;

use Throwable;
use Zephyrus\Http\Request;

/**
 * Fired by HttpKernel each time a throwable is turned into an error response; report errors from here.
 *
 * A failing route or handler reaches a global middleware's $next() as a response, not an exception (unless rethrown).
 * Observation only: map exceptions with withExceptionHandler(), or change the response on ResponseEvent.
 * A listener that throws is logged and skipped; the remaining listeners still run.
 * Fires once per throwable: twice when a handler fails and the exception responder then fails too.
 */
final class ExceptionEvent extends KernelEvent
{
    /** No route matched the request, so this became a 404 or a 405. */
    public const SOURCE_ROUTING = 'routing';

    /** The matched route's handler, or one of its route middlewares, threw. */
    public const SOURCE_HANDLER = 'handler';

    /** A GLOBAL middleware threw, so the pipeline produced no response. */
    public const SOURCE_MIDDLEWARE = 'middleware';

    /** The exception responder itself threw. */
    public const SOURCE_RESPONDER = 'responder';

    /** Request::fromGlobals() truncated the body at a read limit below the configured security.maxBodySize. */
    public const SOURCE_REQUEST = 'request';

    /**
     * @param string $source One of the SOURCE_* constants, describing where the
     *   throwable came from.
     */
    public function __construct(
        Request $request,
        private readonly Throwable $exception,
        private readonly string $source,
    ) {
        parent::__construct($request);
    }

    public function getException(): Throwable
    {
        return $this->exception;
    }

    /**
     * Return where the throwable came from, as one of the SOURCE_* constants.
     */
    public function getSource(): string
    {
        return $this->source;
    }

    /** Returns true for a 404 or 405 (no route matched), which most reporters ignore. */
    public function isRoutingFailure(): bool
    {
        return $this->source === self::SOURCE_ROUTING;
    }
}
