<?php

declare(strict_types=1);

namespace Zephyrus\Security;

/** Why MaxBodySizeMiddleware refused a request, passed to its $onFailure callback. */
final readonly class BodyTooLarge
{
    public function __construct(
        /** The measured size, possibly a false length the client declared: show $maxBytes to the user instead. */
        public int $bytes,
        public int $maxBytes,
    ) {
    }
}
