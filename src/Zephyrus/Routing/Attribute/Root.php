<?php

declare(strict_types=1);

namespace Zephyrus\Routing\Attribute;

use Attribute;

/** Prefixes every route of a controller class with a URL path. */
#[Attribute(Attribute::TARGET_CLASS)]
final class Root
{
    public function __construct(
        public readonly string $prefix,
    ) {
    }
}
