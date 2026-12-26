<?php

declare(strict_types=1);

namespace Zephyrus\Tests\Unit\Core\Config;

use PHPUnit\Framework\TestCase;
use Zephyrus\Core\Config\ConfigSection;
use Zephyrus\Core\Config\Configuration;
use Zephyrus\Core\Config\ConfigurationException;

final class ConfigSectionTest extends TestCase
{
    public function testGetReturnsValueByKey(): void
    {
        $section = new class(['name' => 'TestApp', 'version' => 2]) extends ConfigSection {
        };

        self::assertSame('TestApp', $section->get('name'));
        self::assertSame(2, $section->get('version'));
    }

    public function testGetReturnsDefaultForMissingKey(): void
    {
        $section = new class([]) extends ConfigSection {
        };

        self::assertSame('fallback', $section->get('missing', 'fallback'));
        self::assertNull($section->get('missing'));
    }

    public function testGetSupportsDotNotation(): void
    {
        $section = new class([
            'smtp' => [
                'host' => 'mail.example.com',
                'port' => 587,
            ],
        ]) extends ConfigSection {
        };

        self::assertSame('mail.example.com', $section->get('smtp.host'));
        self::assertSame(587, $section->get('smtp.port'));
        self::assertNull($section->get('smtp.missing'));
    }

    /**
     * @return array<string, mixed>
     */
    private static function upperSnakeValues(): array
    {
        return ['stripe' => ['API_KEY' => 'x', 'Foo_bar' => 'y', 'MAX_ITEMS' => '50']];
    }

    public function testGetReadsANestedKeyWrittenInUpperSnakeCase(): void
    {
        $section = new class(self::upperSnakeValues()) extends ConfigSection {
        };

        self::assertSame('x', $section->get('stripe.API_KEY'));
        self::assertSame('y', $section->get('stripe.Foo_bar'));
        self::assertSame('y', $section->get('stripe.foo_bar'));
    }

    public function testHasSeesANestedKeyWrittenInUpperSnakeCase(): void
    {
        $section = new class(self::upperSnakeValues()) extends ConfigSection {
        };

        self::assertTrue($section->has('stripe.API_KEY'));
        self::assertTrue($section->has('stripe.Foo_bar'));
        self::assertFalse($section->has('stripe.MISSING_KEY'));
    }

    public function testATypedGetterReadsANestedKeyWrittenInUpperSnakeCase(): void
    {
        $section = new class(self::upperSnakeValues()) extends ConfigSection {
        };

        self::assertSame('x', $section->getString('stripe.API_KEY', 'default'));
        self::assertSame(50, $section->getInt('stripe.MAX_ITEMS'));
    }

    public function testAValueFoundUnderTheWholeKeyNormalizedWinsOverTheSegmentsNormalized(): void
    {
        $section = new class(['stripe' => ['APIKEY' => 'old', 'API_KEY' => 'new']]) extends ConfigSection {
        };

        self::assertSame('old', $section->get('stripe.API_KEY'));
    }

    public function testGetStringReturnsTypedValue(): void
    {
        $section = new class(['name' => 'Test', 'count' => 42]) extends ConfigSection {
        };

        self::assertSame('Test', $section->getString('name'));
        self::assertSame('42', $section->getString('count'));
        self::assertSame('default', $section->getString('missing', 'default'));
    }

    public function testGetIntReturnsTypedValue(): void
    {
        $section = new class(['port' => '8080', 'rate' => 3.14]) extends ConfigSection {
        };

        self::assertSame(8080, $section->getInt('port'));
        self::assertSame(3, $section->getInt('rate'));
        self::assertSame(99, $section->getInt('missing', 99));
    }

    public function testGetFloatReturnsTypedValue(): void
    {
        $section = new class(['rate' => '3.14']) extends ConfigSection {
        };

        self::assertSame(3.14, $section->getFloat('rate'));
        self::assertSame(1.5, $section->getFloat('missing', 1.5));
    }

    public function testGetBoolReturnsTypedValue(): void
    {
        $section = new class([
            'enabled' => true,
            'disabled' => false,
            'yes_str' => '1',
            'no_str' => '0',
        ]) extends ConfigSection {
        };

        self::assertTrue($section->getBool('enabled'));
        self::assertFalse($section->getBool('disabled'));
        self::assertTrue($section->getBool('yes_str'));
        self::assertFalse($section->getBool('no_str'));
        self::assertTrue($section->getBool('missing', true));
    }

    public function testGetArrayReturnsTypedValue(): void
    {
        $section = new class([
            'items' => ['a', 'b', 'c'],
            'scalar' => 'not-array',
        ]) extends ConfigSection {
        };

        self::assertSame(['a', 'b', 'c'], $section->getArray('items'));
        self::assertSame([], $section->getArray('scalar'));
        self::assertSame(['default'], $section->getArray('missing', ['default']));
    }

    public function testHasChecksKeyExistence(): void
    {
        $section = new class(['name' => 'Test']) extends ConfigSection {
        };

        self::assertTrue($section->has('name'));
        self::assertFalse($section->has('missing'));
    }

    public function testHasReportsAnExplicitNullAsPresent(): void
    {
        $section = new class(['api_key' => null]) extends ConfigSection {
        };

        self::assertTrue($section->has('apiKey'));
        self::assertNull($section->get('apiKey'));
    }

    public function testHasResolvesDottedKeysAndTreatsAMissingPathAsAbsent(): void
    {
        $section = new class([
            'smtp' => ['host' => 'mail.example.test', 'password' => null],
            'api' => null,
        ]) extends ConfigSection {
        };

        self::assertTrue($section->has('smtp.host'));
        self::assertTrue($section->has('smtp.password'));
        self::assertFalse($section->has('smtp.port'));
        self::assertFalse($section->has('api.token'));
        self::assertFalse($section->has('smtp.host.deeper'));
    }

    public function testHasTreatsAnEmptyKeyAsAbsent(): void
    {
        $section = new class(['name' => 'Test']) extends ConfigSection {
        };

        self::assertFalse($section->has(''));
    }

    public function testNormalizesSnakeCaseKeys(): void
    {
        $section = new class([
            'app_name' => 'Test',
            'api_rate_limit' => 100,
        ]) extends ConfigSection {
        };

        self::assertSame('Test', $section->get('appName'));
        self::assertSame(100, $section->get('apiRateLimit'));
    }

    public function testToArrayReturnsNormalizedValues(): void
    {
        $section = new class(['key' => 'value']) extends ConfigSection {
        };

        self::assertSame(['key' => 'value'], $section->toArray());
    }

    public function testNestedSnakeCaseNormalization(): void
    {
        $section = new class([
            'smtp_config' => [
                'mail_host' => 'example.com',
                'mail_port' => 465,
            ],
        ]) extends ConfigSection {
        };

        self::assertSame('example.com', $section->get('smtpConfig.mailHost'));
        self::assertSame(465, $section->get('smtpConfig.mailPort'));
    }

    public function testASubclassThatOmitsFromArrayStillHydratesThroughConfiguration(): void
    {
        $config = Configuration::fromArray([
            'plain' => ['name' => 'Test', 'retries' => 3],
        ], sectionFactories: [
            'plain' => PlainSectionConfig::class,
        ]);

        $section = $config->section('plain');

        self::assertInstanceOf(PlainSectionConfig::class, $section);
        self::assertSame('Test', $section->getString('name'));
        self::assertSame(3, $section->getInt('retries'));
    }

    public function testTheDefaultFactoryReturnsTheSubclassAndNotTheBase(): void
    {
        $section = PlainSectionConfig::fromArray(['a' => 1]);

        self::assertInstanceOf(PlainSectionConfig::class, $section);
        self::assertSame(1, $section->get('a'));
    }

    public function testASubclassOverrideStillWins(): void
    {
        $section = HydratingSectionConfig::fromArray(['name' => 'Overridden']);

        self::assertInstanceOf(HydratingSectionConfig::class, $section);
        self::assertSame('Overridden', $section->name);
    }

    public function testAnAnonymousSubclassIsStillDirectlyInstantiable(): void
    {
        $section = new class(['key' => 'value']) extends ConfigSection {
        };

        self::assertSame('value', $section->get('key'));
        self::assertSame('value', ($section::fromArray(['key' => 'value']))->get('key'));
    }

    public function testATypeRefusalOfAnApplicationSectionNamesItsClass(): void
    {
        $section = new class(['port' => 'abc']) extends ConfigSection {
        };

        try {
            $section->getInt('port');
            self::fail('expected a refusal');
        } catch (ConfigurationException $e) {
            self::assertSame(
                sprintf("Configuration section '%s' field 'port' has invalid value \"abc\": is not an integer.", $section::class),
                $e->getMessage(),
            );
        }
    }

    private const array SECTION_NAME_REFUSALS = [
        'getInt' => "Configuration section 'custom' field 'port' has invalid value \"abc\": is not an integer.",
        'getBool' => "Configuration section 'custom' field 'on' has invalid value \"maybe\": is not a boolean; use true/false, 1/0, on/off or yes/no.",
    ];

    public function testASectionNameOverrideIsUsedByTheBooleanAndTheTypeRefusals(): void
    {
        $section = new class(['port' => 'abc', 'on' => 'maybe']) extends ConfigSection {
            protected function sectionName(): string
            {
                return 'custom';
            }
        };

        foreach (['getInt' => 'port', 'getBool' => 'on'] as $getter => $key) {
            try {
                $section->$getter($key);
                self::fail('expected a refusal');
            } catch (ConfigurationException $e) {
                self::assertSame(self::SECTION_NAME_REFUSALS[$getter], $e->getMessage());
            }
        }
    }

    public function testARefusedValueIsHiddenFromTheTraceFrames(): void
    {
        $section = new class(['password' => ['ArrSecret7']]) extends ConfigSection {
        };
        $previous = ini_get('zend.exception_ignore_args');
        ini_set('zend.exception_ignore_args', '0');

        try {
            $section->getString('password');
            self::fail('expected a refusal');
        } catch (ConfigurationException $e) {
            self::assertStringNotContainsString('ArrSecret7', print_r($e->getTrace(), true));
        } finally {
            ini_set('zend.exception_ignore_args', (string) $previous);
        }
    }
}

final class PlainSectionConfig extends ConfigSection
{
}

final class HydratingSectionConfig extends ConfigSection
{
    public string $name = '';

    public static function fromArray(array $values): static
    {
        $instance = new static($values);
        $instance->name = $instance->getString('name', 'fallback');

        return $instance;
    }
}
