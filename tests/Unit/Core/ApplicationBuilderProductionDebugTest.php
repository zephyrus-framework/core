<?php

declare(strict_types=1);

namespace Zephyrus\Tests\Unit\Core;

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Tracy\Debugger;
use Zephyrus\Core\App;
use Zephyrus\Core\ApplicationBuilder;
use Zephyrus\Core\Config\Configuration;
use Zephyrus\Http\Request;
use Zephyrus\Http\Response;
use Zephyrus\Security\ContentSecurityPolicy;
use Zephyrus\Security\ContentSecurityPolicyMiddleware;

final class ApplicationBuilderProductionDebugTest extends TestCase
{
    protected function tearDown(): void
    {
        App::reset();
    }

    public function testProductionWithDebugResolvesToDebugOff(): void
    {
        $builder = ApplicationBuilder::fromConfiguration(Configuration::fromArray([
            'application' => ['environment' => 'production', 'debug' => true],
        ]));

        self::assertFalse($builder->isDebugEnabledForBoot());
    }

    public function testStagingWithDebugResolvesToDebugOff(): void
    {
        $builder = ApplicationBuilder::fromConfiguration(Configuration::fromArray([
            'application' => ['environment' => 'staging', 'debug' => true],
        ]));

        self::assertFalse($builder->isDebugEnabledForBoot());
    }

    public function testDevelopmentWithDebugIsUntouched(): void
    {
        $builder = ApplicationBuilder::fromConfiguration(Configuration::fromArray([
            'application' => ['environment' => 'development', 'debug' => true],
        ]));

        self::assertTrue($builder->isDebugEnabledForBoot());
    }

    public function testAnExplicitAcknowledgementRestoresIt(): void
    {
        $builder = ApplicationBuilder::fromConfiguration(Configuration::fromArray([
            'application' => ['environment' => 'production', 'debug' => true],
        ]))->withProductionDebugAcknowledged();

        self::assertTrue($builder->isDebugEnabledForBoot());
    }

    public function testAcknowledgementIsImmutableLikeEveryOtherBuilderOption(): void
    {
        $builder = ApplicationBuilder::fromConfiguration(Configuration::fromArray([
            'application' => ['environment' => 'production', 'debug' => true],
        ]));

        $acknowledged = $builder->withProductionDebugAcknowledged();

        self::assertFalse($builder->isDebugEnabledForBoot());
        self::assertTrue($acknowledged->isDebugEnabledForBoot());
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testBuildPublishesTheEffectiveDebugFlag(): void
    {
        $this->buildQuietly(Configuration::fromArray([
            'application' => ['environment' => 'production', 'debug' => true],
        ]));
        self::assertFalse(App::isDebug());

        $this->buildQuietly(Configuration::fromArray([
            'application' => ['environment' => 'development', 'debug' => true],
        ]));
        self::assertTrue(App::isDebug());
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testAProductionBuildThatRefusedDebugDoesNotWarnAboutUnsafeInline(): void
    {
        $this->buildQuietly(Configuration::fromArray([
            'application' => ['environment' => 'production', 'debug' => true],
        ]));

        $warnings = [];
        set_error_handler(static function (int $errno, string $message) use (&$warnings): bool {
            $warnings[] = $message;

            return true;
        }, E_USER_WARNING);

        try {
            (new ContentSecurityPolicyMiddleware(
                ContentSecurityPolicy::create()->withDirective('script-src', ["'self'", "'unsafe-inline'"]),
                nonceDirectives: ['script-src'],
            ))->process(Request::fromArray('GET', '/p'), static fn (): Response => new Response());
        } finally {
            restore_error_handler();
        }

        self::assertSame([], $warnings);
    }

    private function buildQuietly(Configuration $configuration): void
    {
        $logFile = tempnam(sys_get_temp_dir(), 'zephyrus-debug-guard-');
        self::assertIsString($logFile);
        $previousLog = ini_get('error_log');
        ini_set('error_log', $logFile);

        try {
            ApplicationBuilder::fromConfiguration($configuration)->build();
        } finally {
            ini_set('error_log', $previousLog === false ? '' : $previousLog);
            @unlink($logFile);
        }
    }

    public function testTheRefusalIsWrittenToTheErrorLogOnEveryBoot(): void
    {
        $logFile = tempnam(sys_get_temp_dir(), 'zephyrus-debug-guard-');
        self::assertIsString($logFile);

        $previousLog = ini_get('error_log');
        $previousDisplay = ini_get('log_errors');
        ini_set('error_log', $logFile);
        ini_set('log_errors', '1');

        try {
            ApplicationBuilder::fromConfiguration(Configuration::fromArray([
                'application' => ['environment' => 'production', 'debug' => true],
            ]))->build();

            $written = (string) file_get_contents($logFile);
        } finally {
            ini_set('error_log', $previousLog === false ? '' : $previousLog);
            ini_set('log_errors', $previousDisplay === false ? '1' : $previousDisplay);
            @unlink($logFile);
        }

        self::assertStringContainsString(ApplicationBuilder::PRODUCTION_DEBUG_REFUSED, $written);
    }

    public function testNothingIsLoggedWhenDebugWasNeverAskedFor(): void
    {
        $logFile = tempnam(sys_get_temp_dir(), 'zephyrus-debug-guard-');
        self::assertIsString($logFile);

        $previousLog = ini_get('error_log');
        ini_set('error_log', $logFile);
        ini_set('log_errors', '1');

        try {
            ApplicationBuilder::fromConfiguration(Configuration::fromArray([
                'application' => ['environment' => 'production', 'debug' => false],
            ]))->build();

            $written = (string) file_get_contents($logFile);
        } finally {
            ini_set('error_log', $previousLog === false ? '' : $previousLog);
            @unlink($logFile);
        }

        self::assertStringNotContainsString('PRODUCTION_DEBUG', $written);
        self::assertStringNotContainsString('FORCED OFF', $written);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testBuildingAProductionAppWithDebugNeverEnablesTracy(): void
    {
        // A child process's error_log() goes to stderr and reads as a failure, so it is redirected.
        $logFile = tempnam(sys_get_temp_dir(), 'zephyrus-debug-guard-');
        self::assertIsString($logFile);
        $previousLog = ini_get('error_log');
        ini_set('error_log', $logFile);

        try {
            ApplicationBuilder::fromConfiguration(Configuration::fromArray([
                'application' => ['environment' => 'production', 'debug' => true],
            ]))->build();
        } finally {
            ini_set('error_log', $previousLog === false ? '' : $previousLog);
            @unlink($logFile);
        }

        self::assertFalse(Debugger::isEnabled());
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testAnAcknowledgedProductionDebugStillRefusesARemoteClient(): void
    {
        $_SERVER['REMOTE_ADDR'] = '203.0.113.77';

        ApplicationBuilder::fromConfiguration(Configuration::fromArray([
            'application' => ['environment' => 'production', 'debug' => true],
        ]))->withProductionDebugAcknowledged()->build();

        self::assertTrue(Debugger::isEnabled());
        self::assertTrue(Debugger::$productionMode, 'The remote client must still be refused the Bluescreen.');
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testBuildWithoutConfigurationKeepsDumpSilent(): void
    {
        ApplicationBuilder::create()->build();

        self::assertTrue(Debugger::$productionMode, 'dump() must stay silent when no configuration chose debug mode.');
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testBuildWithoutConfigurationLeavesAHandEnabledDebuggerAlone(): void
    {
        Debugger::enable(Debugger::Development);

        ApplicationBuilder::create()->build();

        self::assertFalse(Debugger::$productionMode);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testBuildHandsTheConfiguredSessionNameToTheDebugger(): void
    {
        ApplicationBuilder::fromConfiguration(Configuration::fromArray([
            'application' => ['environment' => 'development', 'debug' => true],
            'session' => ['name' => 'app_session'],
        ]))->build();

        self::assertContains('app_session', Debugger::$keysToHide);
    }
}
