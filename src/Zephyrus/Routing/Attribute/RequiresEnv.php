<?php

declare(strict_types=1);

namespace Zephyrus\Routing\Attribute;

use Attribute;

/** Registers the routes of a class or method only when an environment variable has the expected value. */
#[Attribute(Attribute::TARGET_CLASS | Attribute::TARGET_METHOD | Attribute::IS_REPEATABLE)]
final class RequiresEnv
{
    public function __construct(
        public readonly string $variable,
        public readonly string $value,
    ) {}
}
