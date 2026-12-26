<?php

declare(strict_types=1);

namespace Zephyrus\Tests\Unit\Core;

use PHPUnit\Framework\TestCase;
use RuntimeException;
use Zephyrus\Core\ExceptionEvent;
use Zephyrus\Core\KernelBuilder;
use Zephyrus\Event\EventDispatcher;
use Zephyrus\Http\Request;
use Zephyrus\Routing\Router;

final class HttpKernelListenerFailureLoggingTest extends TestCase
{
    public function testAFailingExceptionListenerIsWrittenToTheErrorLog(): void
    {
        $events = new EventDispatcher();
        $events->addListener(ExceptionEvent::class, static function (): void {
            throw new RuntimeException('the reporter is broken');
        });

        $kernel = KernelBuilder::create()
            ->withRouter(new Router())
            ->withEventDispatcher($events)
            ->build();

        $logFile = tempnam(sys_get_temp_dir(), 'zephyrus-listener-failure-');
        self::assertIsString($logFile);

        $previousLog = ini_get('error_log');
        ini_set('error_log', $logFile);
        ini_set('log_errors', '1');

        try {
            $response = $kernel->handle(Request::fromArray('GET', '/missing'));
            $written = (string) file_get_contents($logFile);
        } finally {
            ini_set('error_log', $previousLog === false ? '' : $previousLog);
            @unlink($logFile);
        }

        self::assertSame(404, $response->status);

        self::assertStringContainsString('an ExceptionEvent listener failed', $written);
        self::assertStringContainsString('the reporter is broken', $written);
        self::assertStringContainsString(RuntimeException::class, $written);
    }

    public function testNothingIsLoggedWhenNoListenerFails(): void
    {
        $events = new EventDispatcher();
        $events->addListener(ExceptionEvent::class, static function (): void {
        });

        $kernel = KernelBuilder::create()
            ->withRouter(new Router())
            ->withEventDispatcher($events)
            ->build();

        $logFile = tempnam(sys_get_temp_dir(), 'zephyrus-listener-failure-');
        self::assertIsString($logFile);

        $previousLog = ini_get('error_log');
        ini_set('error_log', $logFile);
        ini_set('log_errors', '1');

        try {
            $kernel->handle(Request::fromArray('GET', '/missing'));
            $written = (string) file_get_contents($logFile);
        } finally {
            ini_set('error_log', $previousLog === false ? '' : $previousLog);
            @unlink($logFile);
        }

        self::assertStringNotContainsString('an ExceptionEvent listener failed', $written);
    }
}
