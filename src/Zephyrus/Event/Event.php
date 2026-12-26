<?php

declare(strict_types=1);

namespace Zephyrus\Event;

/** Base class for application events, carrying data from the publisher to its listeners. */
class Event
{
    private bool $propagationStopped = false;

    final public function isPropagationStopped(): bool
    {
        return $this->propagationStopped;
    }

    /**
     * Skips every remaining listener, whatever its priority.
     * The flag is never reset: dispatch a new event instance rather than re-dispatching this one.
     */
    final public function stopPropagation(): void
    {
        $this->propagationStopped = true;
    }
}
