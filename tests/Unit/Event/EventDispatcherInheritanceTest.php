<?php

declare(strict_types=1);

namespace Zephyrus\Tests\Unit\Event;

use PHPUnit\Framework\TestCase;
use RuntimeException;
use Zephyrus\Event\Event;
use Zephyrus\Event\EventDispatcher;

interface AuditableEvent
{
}

class BaseOrderEvent extends Event
{
}

class SpecialisedOrderEvent extends BaseOrderEvent implements AuditableEvent
{
}

final class EventDispatcherInheritanceTest extends TestCase
{
    public function testAParentListenerRunsForASubclassEvent(): void
    {
        $seen = [];

        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(BaseOrderEvent::class, static function () use (&$seen): void {
            $seen[] = 'parent';
        });

        $dispatcher->dispatch(new SpecialisedOrderEvent());

        self::assertSame(['parent'], $seen);
    }

    public function testAnInterfaceListenerRunsForAnImplementingEvent(): void
    {
        $seen = [];

        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(AuditableEvent::class, static function () use (&$seen): void {
            $seen[] = 'audit';
        });

        $dispatcher->dispatch(new SpecialisedOrderEvent());

        self::assertSame(['audit'], $seen);
    }

    public function testAListenerOnTheEventBaseClassSeesEverything(): void
    {
        $seen = 0;

        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(Event::class, static function () use (&$seen): void {
            $seen++;
        });

        $dispatcher->dispatch(new BaseOrderEvent());
        $dispatcher->dispatch(new SpecialisedOrderEvent());

        self::assertSame(2, $seen);
    }

    public function testTheExactClassAndItsAncestorsBothRun(): void
    {
        $seen = [];

        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(BaseOrderEvent::class, static function () use (&$seen): void {
            $seen[] = 'parent';
        });
        $dispatcher->addListener(SpecialisedOrderEvent::class, static function () use (&$seen): void {
            $seen[] = 'exact';
        });

        $dispatcher->dispatch(new SpecialisedOrderEvent());

        self::assertSame(['exact', 'parent'], $seen);
    }

    public function testPriorityStillWinsAcrossTheHierarchy(): void
    {
        $seen = [];

        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(SpecialisedOrderEvent::class, static function () use (&$seen): void {
            $seen[] = 'exact-low';
        }, priority: -5);
        $dispatcher->addListener(BaseOrderEvent::class, static function () use (&$seen): void {
            $seen[] = 'parent-high';
        }, priority: 10);

        $dispatcher->dispatch(new SpecialisedOrderEvent());

        self::assertSame(['parent-high', 'exact-low'], $seen);
    }

    public function testStopPropagationStillHaltsAcrossTheHierarchy(): void
    {
        $seen = [];

        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(SpecialisedOrderEvent::class, static function (Event $e) use (&$seen): void {
            $seen[] = 'exact';
            $e->stopPropagation();
        });
        $dispatcher->addListener(BaseOrderEvent::class, static function () use (&$seen): void {
            $seen[] = 'parent';
        });

        $dispatcher->dispatch(new SpecialisedOrderEvent());

        self::assertSame(['exact'], $seen);
    }

    public function testAParentEventDoesNotRunItsSubclassListeners(): void
    {
        $seen = [];

        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(SpecialisedOrderEvent::class, static function () use (&$seen): void {
            $seen[] = 'child';
        });

        $dispatcher->dispatch(new BaseOrderEvent());

        self::assertSame([], $seen);
    }

    public function testGetListenersStaysExactSoItMirrorsRemoveListener(): void
    {
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(BaseOrderEvent::class, static fn(): null => null);

        self::assertCount(0, $dispatcher->getListeners(SpecialisedOrderEvent::class));
        self::assertFalse($dispatcher->hasListeners(SpecialisedOrderEvent::class));
    }

    public function testApplicableListenersIsTheHonestAnswerToWhatWillRun(): void
    {
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(BaseOrderEvent::class, static fn(): null => null);
        $dispatcher->addListener(SpecialisedOrderEvent::class, static fn(): null => null);

        self::assertCount(2, $dispatcher->applicableListeners(SpecialisedOrderEvent::class));
        self::assertCount(1, $dispatcher->applicableListeners(BaseOrderEvent::class));
    }

    public function testAThrowingListenerStillPropagatesByDefault(): void
    {
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(BaseOrderEvent::class, static function (): void {
            throw new RuntimeException('broken');
        });

        $this->expectException(RuntimeException::class);
        $dispatcher->dispatch(new BaseOrderEvent());
    }

    public function testAnErrorHandlerIsolatesEachListenerFromTheNext(): void
    {
        $seen = [];
        $failures = [];

        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(BaseOrderEvent::class, static function (): void {
            throw new RuntimeException('reporter one is broken');
        }, priority: 10);
        $dispatcher->addListener(BaseOrderEvent::class, static function () use (&$seen): void {
            $seen[] = 'reporter-two';
        }, priority: 0);

        $dispatcher->dispatch(
            new BaseOrderEvent(),
            static function (\Throwable $failure) use (&$failures): void {
                $failures[] = $failure->getMessage();
            },
        );

        self::assertSame(['reporter-two'], $seen);
        self::assertSame(['reporter one is broken'], $failures);
    }

    public function testTheErrorHandlerReceivesTheEventItWasDispatchedFor(): void
    {
        $received = null;
        $event = new BaseOrderEvent();

        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(BaseOrderEvent::class, static function (): void {
            throw new RuntimeException('boom');
        });

        $dispatcher->dispatch($event, static function (\Throwable $t, Event $e) use (&$received): void {
            $received = $e;
        });

        self::assertSame($event, $received);
    }
}
