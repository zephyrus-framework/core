<?php

declare(strict_types=1);

namespace Zephyrus\Http;

/** Sends a Response to the PHP SAPI; a test double may capture it instead. */
interface EmitterInterface
{
    public function emit(Response $response): void;
}
