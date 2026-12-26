<?php

declare(strict_types=1);

namespace Zephyrus\Data;

/** A query parameter bound as raw bytes, for a bytea column or ?::bytea; a bytea column is read back as a stream. */
final readonly class Binary
{
    public function __construct(public string $bytes)
    {
    }
}
