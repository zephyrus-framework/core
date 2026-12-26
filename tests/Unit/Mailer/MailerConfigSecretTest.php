<?php

declare(strict_types=1);

namespace Zephyrus\Tests\Unit\Mailer;

use PHPUnit\Framework\TestCase;
use Zephyrus\Core\Config\ConfigSection;
use Zephyrus\Mailer\MailerConfig;

final class MailerConfigSecretTest extends TestCase
{
    private function config(): MailerConfig
    {
        return MailerConfig::fromArray([
            'smtp' => [
                'host' => 'smtp.example.test',
                'username' => 'app',
                'password' => 'super-secret-smtp',
                'encryption' => 'tls',
            ],
        ]);
    }

    public function testTheExportedArrayDoesNotCarryThePassword(): void
    {
        $export = $this->config()->toArray();

        self::assertSame(ConfigSection::REDACTED, $export['smtp']['password']);
        self::assertStringNotContainsString('super-secret-smtp', json_encode($export, JSON_THROW_ON_ERROR));
    }

    public function testTheTypedPropertyIsStillReadableByTheApplication(): void
    {
        self::assertSame('super-secret-smtp', $this->config()->smtpPassword);
    }

    public function testNeitherCopySurvivesADebugDump(): void
    {
        $dump = print_r($this->config()->__debugInfo(), true);

        self::assertStringNotContainsString('super-secret-smtp', $dump);
        self::assertStringContainsString(ConfigSection::REDACTED, $dump);
        self::assertStringContainsString('smtp.example.test', $dump);
    }

    public function testAnAbsentPasswordIsNotMadeToLookConfigured(): void
    {
        $debug = MailerConfig::fromArray(['smtp' => ['host' => 'localhost']])->__debugInfo();

        self::assertSame('', $debug['smtpPassword']);
    }

    public function testTheDebugViewListsEveryFieldWithOnlyThePasswordMasked(): void
    {
        $config = MailerConfig::fromArray([
            'smtp' => [
                'host' => 'smtp.example.test',
                'port' => 2525,
                'username' => 'app',
                'password' => 'super-secret-smtp',
                'encryption' => 'tls',
            ],
            'from' => ['address' => 'noreply@example.test', 'name' => 'Example'],
        ]);

        self::assertSame([
            'smtpHost' => 'smtp.example.test',
            'smtpPort' => 2525,
            'smtpUsername' => 'app',
            'smtpPassword' => ConfigSection::REDACTED,
            'smtpEncryption' => 'tls',
            'fromAddress' => 'noreply@example.test',
            'fromName' => 'Example',
            'values' => $config->toArray(),
        ], $config->__debugInfo());
    }
}
