<?php

declare(strict_types=1);

namespace Zephyrus\Event;

/**
 * Groups several listeners in one class, registered with EventDispatcher::addSubscriber().
 *
 * Entries are 'method' or ['method'] (priority 0), or ['method', priority], higher first; the method must be public.
 */
interface EventSubscriberInterface
{
    /**
     * Return the event-to-listener map of this subscriber.
     *
     * @return array<class-string<Event>, string|array{0: string, 1?: int}>
     */
    public static function getSubscribedEvents(): array;
}
