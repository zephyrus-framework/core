<?php

declare(strict_types=1);

namespace Zephyrus\Tests\Unit\Security;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use SensitiveParameter;
use Zephyrus\Core\Config\ConfigKeys;
use Zephyrus\Core\Config\DatabaseConfig;
use Zephyrus\Mailer\MailerConfig;
use Zephyrus\Routing\RouteSignature;
use Zephyrus\Security\Cryptography;
use Zephyrus\Security\CryptographyException;
use Zephyrus\Security\HeaderTokenGuard;
use Zephyrus\Session\SessionCsrfTokenManager;

final class SensitiveParameterTest extends TestCase
{
    /**
     * @return array<string, array{0: class-string, 1: string, 2: string}>
     */
    public static function sensitiveParameterProvider(): array
    {
        $cases = [
            [Cryptography::class, 'encrypt', 'plaintext'],
            [Cryptography::class, 'encrypt', 'key'],
            [Cryptography::class, 'decrypt', 'encoded'],
            [Cryptography::class, 'decrypt', 'key'],
            [Cryptography::class, 'hashPassword', 'password'],
            [Cryptography::class, 'hashPassword', 'pepper'],
            [Cryptography::class, 'verifyPassword', 'password'],
            [Cryptography::class, 'verifyPassword', 'hash'],
            [Cryptography::class, 'verifyPassword', 'pepper'],
            [Cryptography::class, 'needsRehash', 'hash'],
            [Cryptography::class, 'hash', 'data'],
            [Cryptography::class, 'hash', 'key'],
            [Cryptography::class, 'hashFile', 'key'],
            [Cryptography::class, 'encodeKey', 'key'],
            [Cryptography::class, 'decodeKey', 'encoded'],
            [RouteSignature::class, '__construct', 'secret'],
            [HeaderTokenGuard::class, '__construct', 'expectedToken'],
            [SessionCsrfTokenManager::class, 'isTokenValid', 'submitted'],
            [DatabaseConfig::class, '__construct', 'password'],
            [MailerConfig::class, 'fromArray', 'values'],
            [ConfigKeys::class, 'read', 'values'],
        ];

        $named = [];
        foreach ($cases as $case) {
            $named[$case[0] . '::' . $case[1] . '($' . $case[2] . ')'] = $case;
        }

        return $named;
    }

    /**
     * @param class-string $class
     */
    #[DataProvider('sensitiveParameterProvider')]
    public function testSecretParameterIsMarkedSensitive(string $class, string $method, string $parameter): void
    {
        $reflection = new ReflectionMethod($class, $method);

        foreach ($reflection->getParameters() as $candidate) {
            if ($candidate->getName() !== $parameter) {
                continue;
            }

            self::assertNotEmpty(
                $candidate->getAttributes(SensitiveParameter::class),
                sprintf('%s::%s() parameter $%s must carry #[\SensitiveParameter].', $class, $method, $parameter),
            );

            return;
        }

        self::fail(sprintf('%s::%s() has no parameter named $%s.', $class, $method, $parameter));
    }

    public function testEncryptionKeyIsRedactedFromAThrownStackTrace(): void
    {
        $previous = ini_get('zend.exception_ignore_args');
        // As Tracy's Debugger::enable() does: at 1, the trace would hold no arguments to check.
        ini_set('zend.exception_ignore_args', '0');

        $key = 'k3y-Th4t-1s-N0t-32-byt3s-l0ng';
        $plaintext = 'Jean Tremblay / 111 222 333';

        try {
            Cryptography::encrypt($plaintext, $key);
            self::fail('Expected the short key to be rejected.');
        } catch (CryptographyException $exception) {
            $arguments = [];
            // Not getTraceAsString(): it truncates arguments to 15 characters and would hide a leak.
            foreach ($exception->getTrace() as $frame) {
                foreach ($frame['args'] ?? [] as $argument) {
                    if (is_string($argument)) {
                        $arguments[] = $argument;
                    }
                }
            }

            self::assertNotContains($key, $arguments, 'The encryption key reached the stack trace.');
            self::assertNotContains($plaintext, $arguments, 'The plaintext reached the stack trace.');
        } finally {
            ini_set('zend.exception_ignore_args', $previous === false ? '1' : $previous);
        }
    }
}
