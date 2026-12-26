<?php

declare(strict_types=1);

namespace Zephyrus\Core;

use Zephyrus\Event\EventSubscriberInterface;

/**
 * Base class for subscribers to the HttpKernel lifecycle: override onRequest() and/or onResponse().
 */
abstract class KernelSubscriber implements EventSubscriberInterface
{
    /** @return array<class-string, array{0: string, 1: int}> */
    final public static function getSubscribedEvents(): array
    {
        return [
            RequestEvent::class  => ['onRequest',  static::requestPriority()],
            ResponseEvent::class => ['onResponse', static::responsePriority()],
        ];
    }

    /** Called before routing; $event->setResponse() short-circuits the request and stops propagation. */
    public function onRequest(RequestEvent $event): void {}

    /** Called after the response is built; inspect it, or replace it with $event->setResponse(). */
    public function onResponse(ResponseEvent $event): void {}

    /** Priority of the RequestEvent listener: higher values run first. */
    protected static function requestPriority(): int
    {
        return 0;
    }

    /** Priority of the ResponseEvent listener: higher values run first. */
    protected static function responsePriority(): int
    {
        return 0;
    }
}
