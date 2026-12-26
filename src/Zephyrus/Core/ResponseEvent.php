<?php

declare(strict_types=1);

namespace Zephyrus\Core;

use Zephyrus\Http\Request;
use Zephyrus\Http\Response;

/**
 * Fired by HttpKernel with the response it is about to return: routed, error or short-circuit.
 *
 * Every listener runs, and each may replace the response in turn.
 */
final class ResponseEvent extends KernelEvent
{
    public function __construct(
        Request $request,
        private Response $response,
    ) {
        parent::__construct($request);
    }

    public function getResponse(): Response
    {
        return $this->response;
    }

    public function setResponse(Response $response): void
    {
        $this->response = $response;
    }
}
