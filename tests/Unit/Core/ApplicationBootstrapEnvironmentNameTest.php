<?php

declare(strict_types=1);

namespace Zephyrus\Tests\Unit\Core;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Zephyrus\Core\Bootstrap\ApplicationBootstrap;
use Zephyrus\Core\Config\ConfigurationException;

final class ApplicationBootstrapEnvironmentNameTest extends TestCase
{
    /**
     * @return array<string, array{0: string}>
     */
    public static function environmentsWithSeparators(): array
    {
        return [
            'a parent traversal' => ['../secrets'],
            'an absolute path' => ['/etc/passwd'],
            'a windows separator' => ['..\\\\secrets'],
            'a nested name' => ['staging/eu'],
        ];
    }

    #[DataProvider('environmentsWithSeparators')]
    public function testAnEnvironmentNameWithAPathSeparatorIsRefused(string $environment): void
    {
        try {
            ApplicationBootstrap::configPathsForDirectory(
                configDir: '/tmp/zephyrus-config',
                baseName: 'app',
                environment: $environment,
            );
            self::fail('expected a refusal');
        } catch (ConfigurationException $e) {
            self::assertSame('Config environment name must not contain path separators.', $e->getMessage());
        }
    }

    public function testAnOrdinaryEnvironmentNameStillResolves(): void
    {
        $paths = ApplicationBootstrap::configPathsForDirectory(
            configDir: '/tmp/zephyrus-config',
            baseName: 'app',
            environment: 'production',
        );

        self::assertSame('/tmp/zephyrus-config/app.php', $paths['required']);
        self::assertContains('/tmp/zephyrus-config/app.local.php', $paths['optional']);
        self::assertContains('/tmp/zephyrus-config/app.production.php', $paths['optional']);
    }

    public function testABlankEnvironmentStillDisablesEnvironmentSpecificLoading(): void
    {
        $paths = ApplicationBootstrap::configPathsForDirectory(
            configDir: '/tmp/zephyrus-config',
            baseName: 'app',
            environment: '   ',
        );

        self::assertSame(['/tmp/zephyrus-config/app.local.php'], $paths['optional']);
    }
}
