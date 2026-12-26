<?php

declare(strict_types=1);

namespace Zephyrus\Data;

use Attribute;

/** Marks a public property that Entity::jsonSerialize() leaves out; no other class honours it. */
#[Attribute(Attribute::TARGET_PROPERTY)]
final class JsonIgnore
{
}
