<?php

declare(strict_types=1);

namespace Zephyrus\Tests\Unit\Core\Config;

use PHPUnit\Framework\TestCase;
use Zephyrus\Core\Config\ConfigBoolean;
use Zephyrus\Core\Config\ConfigSection;
use Zephyrus\Core\Config\ConfigurationException;

final class ConfigSectionSecretRefusalTest extends TestCase
{
    private const string LEAK = 'sk_live_DO_NOT_LEAK';

    /**
     * @param list<string> $secretKeys
     * @param array<string, mixed> $values
     */
    private static function section(array $secretKeys, array $values): ConfigSection
    {
        return new class($secretKeys, $values) extends ConfigSection {
            /**
             * @param list<string> $secretKeys
             * @param array<string, mixed> $values
             */
            public function __construct(array $secretKeys, array $values)
            {
                $this->secretKeys = $secretKeys;
                parent::__construct($values);
            }

            protected function sectionName(): string
            {
                return 'ApiConfig';
            }
        };
    }

    private static function refusal(callable $read): ConfigurationException
    {
        try {
            $read();
        } catch (ConfigurationException $e) {
            return $e;
        }
        self::fail('expected a refusal');
    }

    public function testAnIntegerRefusalOfASecretKeyHidesTheValue(): void
    {
        $section = self::section(['token'], ['token' => self::LEAK]);

        $e = self::refusal(fn () => $section->getInt('token'));

        self::assertSame(
            "Configuration section 'ApiConfig' field 'token' has invalid value [value]: is not an integer.",
            $e->getMessage(),
        );
        self::assertSame($e->getMessage(), $e->messageWithoutValue());
        self::assertSame('ApiConfig', $e->section());
        self::assertSame('token', $e->field());
        self::assertSame('is not an integer', $e->reason());
    }

    public function testAFloatRefusalOfASecretKeyHidesTheValue(): void
    {
        $section = self::section(['token'], ['token' => self::LEAK]);

        $e = self::refusal(fn () => $section->getFloat('token'));

        self::assertSame(
            "Configuration section 'ApiConfig' field 'token' has invalid value [value]: is not a number.",
            $e->getMessage(),
        );
    }

    public function testANonFiniteFloatOfASecretKeyIsRefusedWithoutTheValue(): void
    {
        $section = self::section(['token'], ['token' => NAN]);

        $e = self::refusal(fn () => $section->getFloat('token'));

        self::assertSame(
            "Configuration section 'ApiConfig' field 'token' has invalid value [value]: is not a finite number.",
            $e->getMessage(),
        );
    }

    public function testABooleanRefusalOfASecretKeyHidesTheValue(): void
    {
        $section = self::section(['token'], ['token' => self::LEAK]);

        $e = self::refusal(fn () => $section->getBool('token'));

        self::assertSame(
            "Configuration section 'ApiConfig' field 'token' has invalid value [value]: "
                . 'is not a boolean; use true/false, 1/0, on/off or yes/no.',
            $e->getMessage(),
        );
        self::assertSame($e->getMessage(), $e->messageWithoutValue());
    }

    public function testANullSecretBooleanKeepsTheUnsetEnvHint(): void
    {
        $e = self::refusal(fn () => ConfigBoolean::parse('ApiConfig', 'token', null, true));

        self::assertSame(
            "Configuration section 'ApiConfig' field 'token' has invalid value [value]: "
                . 'is not a boolean; use true/false, 1/0, on/off or yes/no; '
                . 'an unset !env without a default reads as null; add a default, such as !env NAME, false.',
            $e->getMessage(),
        );
    }

    public function testAStringRefusalOfASecretArrayHidesTheValue(): void
    {
        $section = self::section(['token'], ['token' => [self::LEAK]]);

        $e = self::refusal(fn () => $section->getString('token'));

        self::assertSame(
            "Configuration section 'ApiConfig' field 'token' has invalid value [value]: "
                . 'is not representable as a string.',
            $e->getMessage(),
        );
    }

    public function testANestedSecretKeyHidesTheValue(): void
    {
        $section = self::section(['api.token'], ['api' => ['token' => self::LEAK]]);

        $e = self::refusal(fn () => $section->getInt('api.token'));

        self::assertSame(
            "Configuration section 'ApiConfig' field 'api.token' has invalid value [value]: is not an integer.",
            $e->getMessage(),
        );
    }

    public function testAKeyUnderASecretParentHidesTheValue(): void
    {
        $section = self::section(['api'], ['api' => ['token' => self::LEAK]]);

        $e = self::refusal(fn () => $section->getInt('api.token'));

        self::assertSame(
            "Configuration section 'ApiConfig' field 'api.token' has invalid value [value]: is not an integer.",
            $e->getMessage(),
        );
    }

    public function testASecretKeyMatchesAcrossSnakeAndCamelSpellings(): void
    {
        $section = self::section(['apiToken'], ['api_token' => self::LEAK]);

        $e = self::refusal(fn () => $section->getInt('api_token'));

        self::assertSame(
            "Configuration section 'ApiConfig' field 'api_token' has invalid value [value]: is not an integer.",
            $e->getMessage(),
        );
    }

    public function testASiblingOfASecretKeyStillShowsItsValue(): void
    {
        $section = self::section(['api.token'], ['api' => ['token' => self::LEAK, 'timeout' => 'soon']]);

        $e = self::refusal(fn () => $section->getInt('api.timeout'));

        self::assertSame(
            "Configuration section 'ApiConfig' field 'api.timeout' has invalid value \"soon\": is not an integer.",
            $e->getMessage(),
        );
    }

    public function testAParentOfASecretKeyStillShowsItsValue(): void
    {
        $section = self::section(['api.token'], ['api' => 'plain']);

        $e = self::refusal(fn () => $section->getInt('api'));

        self::assertSame(
            "Configuration section 'ApiConfig' field 'api' has invalid value \"plain\": is not an integer.",
            $e->getMessage(),
        );
    }
}
