<?php

declare(strict_types=1);

namespace Zephyrus\Core;

use Exception;
use Throwable;

/**
 * Wraps an unhandled exception on its way to the caller of HttpKernel::handle(), so it is not handled twice.
 *
 * @internal Never escapes HttpKernel: handle() unwraps it and throws the original.
 */
final class KernelRethrowSignal extends Exception
{
    public function __construct(public readonly Throwable $original)
    {
        parent::__construct($original->getMessage(), (int) $original->getCode(), $original);
    }
}
