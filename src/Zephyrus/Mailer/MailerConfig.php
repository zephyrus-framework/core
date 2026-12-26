<?php

declare(strict_types=1);

namespace Zephyrus\Mailer;

use Zephyrus\Core\Config\ConfigKeys;
use Zephyrus\Core\Config\ConfigSection;
use Zephyrus\Core\Config\ConfigurationException;

/**
 * Configuration of the "mailer" section.
 *
 * With an empty from.address, setFrom() is skipped and PHPMailer sends an empty From header.
 */
final class MailerConfig extends ConfigSection
{
    /**
     * 'tls' is STARTTLS, 'ssl' implicit TLS, '' no encryption at all (local sinks only).
     *
     * @var list<string>
     */
    public const array ENCRYPTIONS = ['tls', 'ssl', ''];

    private const array SPELLINGS = [
        'smtpHost' => ['smtp.host'],
        'smtpPort' => ['smtp.port'],
        'smtpUsername' => ['smtp.username'],
        'smtpPassword' => ['smtp.password'],
        'smtpEncryption' => ['smtp.encryption'],
        'fromAddress' => ['from.address'],
        'fromName' => ['from.name'],
    ];

    /**
     * Config keys whose value toArray() redacts.
     *
     * @var list<string>
     */
    protected array $secretKeys = ['smtp.password'];

    public readonly string $smtpHost;
    public readonly int $smtpPort;
    public readonly string $smtpUsername;
    public readonly string $smtpPassword;
    public readonly string $smtpEncryption;
    public readonly string $fromAddress;
    public readonly string $fromName;

    /**
     * @param array<string, mixed> $values
     * @throws ConfigurationException when a key is unknown, a value has the wrong type or smtp.encryption is
     *         outside ENCRYPTIONS.
     */
    public static function fromArray(#[\SensitiveParameter] array $values): static
    {
        ConfigKeys::read('mailer', $values, self::SPELLINGS, mappingExamples: [
            'smtp' => '{ host: mail.example.com, port: 587 }',
            'from' => '{ address: noreply@example.com }',
        ]);
        $instance = new static($values);
        $instance->smtpHost = $instance->getString('smtp.host', 'localhost');
        $instance->smtpPort = $instance->getInt('smtp.port', 587);
        if (is_array($instance->values['smtp'] ?? null) && array_key_exists('port', $instance->values['smtp'])) {
            $instance->values['smtp']['port'] = $instance->smtpPort;
        }
        $instance->smtpUsername = $instance->getString('smtp.username', '');
        $instance->smtpPassword = $instance->getString('smtp.password', '');
        $instance->smtpEncryption = self::normalizeEncryption(
            $instance->getString('smtp.encryption', 'tls'),
        );
        $instance->fromAddress = $instance->getString('from.address', '');
        $instance->fromName = $instance->getString('from.name', '');
        return $instance;
    }

    protected function sectionName(): string
    {
        return 'mailer';
    }

    /**
     * Masks the password in var_dump() and print_r(): var_export(), json_encode(), serialize() and reflection show it.
     *
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return [
            'smtpHost' => $this->smtpHost,
            'smtpPort' => $this->smtpPort,
            'smtpUsername' => $this->smtpUsername,
            'smtpPassword' => $this->smtpPassword === '' ? '' : self::REDACTED,
            'smtpEncryption' => $this->smtpEncryption,
            'fromAddress' => $this->fromAddress,
            'fromName' => $this->fromName,
            'values' => $this->toArray(),
        ];
    }

    /**
     * @throws ConfigurationException
     */
    private static function normalizeEncryption(string $value): string
    {
        $normalized = strtolower(trim($value));

        if (!in_array($normalized, self::ENCRYPTIONS, true)) {
            throw ConfigurationException::invalidValue(
                'mailer',
                'smtp.encryption',
                $value,
                "must be one of 'tls', 'ssl' or '' (empty, meaning no encryption at all); "
                . 'PHPMailer matches this value with a strict identity, so this value would have '
                . 'silently fallen back to opportunistic STARTTLS and sent the credentials in '
                . 'cleartext against a server that does not advertise it',
            );
        }

        return $normalized;
    }
}
