<?php

declare(strict_types=1);

namespace Zephyrus\Routing\Attribute;

use Attribute;

/** Declares a route on a controller method. */
#[Attribute(Attribute::TARGET_METHOD | Attribute::IS_REPEATABLE)]
final class Route
{
    /**
     * @param array<string, string> $constraints Regex per placeholder name.
     * @param array<int, string> $middlewares Middleware or middleware group names.
     */
    public function __construct(
        public readonly string $path,
        public readonly string $method = 'GET',
        public readonly array $constraints = [],
        public readonly array $middlewares = [],
        public readonly string $name = '',
    ) {
    }
}
