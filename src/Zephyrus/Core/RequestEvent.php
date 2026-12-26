<?php

declare(strict_types=1);

namespace Zephyrus\Core;

use Zephyrus\Http\Response;

/**
 * Fired by HttpKernel before routing; setResponse() short-circuits routing, and ResponseEvent still fires.
 *
 * Listeners run before the kernel refuses a truncated body (413) or an incomplete one (400), and can answer instead.
 */
final class RequestEvent extends KernelEvent
{
    private ?Response $response = null;

    /** Sets a short-circuit response, which also stops propagation to further listeners. */
    public function setResponse(Response $response): void
    {
        $this->response = $response;
        $this->stopPropagation();
    }

    public function getResponse(): ?Response
    {
        return $this->response;
    }

    public function hasResponse(): bool
    {
        return $this->response !== null;
    }
}
