<?php

declare(strict_types=1);

namespace Zephyrus\Tests\Unit;

use PHPUnit\Framework\TestCase;

final class EscapeHelperTest extends TestCase
{
    public function testHelperIsDeclared(): void
    {
        self::assertTrue(function_exists('e'), 'functions.php must declare the escaping helper.');
    }

    public function testEscapesTheFiveHtmlSignificantCharacters(): void
    {
        self::assertSame(
            '&lt;script&gt;alert(&#039;x&#039;)&lt;/script&gt;',
            e("<script>alert('x')</script>"),
        );
        self::assertSame('&amp;', e('&'));
        self::assertSame('&quot;', e('"'));
    }

    public function testEscapesSingleQuotesSoASingleQuotedAttributeCannotBeBrokenOut(): void
    {
        self::assertSame('&#039; onmouseover=&#039;alert(1)', e("' onmouseover='alert(1)"));
    }

    public function testInvalidUtf8SubstitutesTheReplacementCharacterInsteadOfVanishing(): void
    {
        $invalid = "valid\xB1\x31invalid";

        self::assertNotSame('', e($invalid));
        self::assertStringContainsString("\u{FFFD}", e($invalid));
        self::assertStringStartsWith('valid', e($invalid));
    }

    public function testDoesNotDoubleEscapeBecauseItIsNotItsJob(): void
    {
        self::assertSame('&amp;amp;', e('&amp;'));
    }

    public function testAcceptsNullAndReturnsAnEmptyString(): void
    {
        self::assertSame('', e(null));
    }

    public function testAcceptsStringable(): void
    {
        $stringable = new class implements \Stringable {
            public function __toString(): string
            {
                return '<b>value</b>';
            }
        };

        self::assertSame('&lt;b&gt;value&lt;/b&gt;', e($stringable));
    }

    public function testAcceptsScalarsWithPhpEchoSemantics(): void
    {
        self::assertSame('42', e(42));
        self::assertSame('1.5', e(1.5));
        self::assertSame('1', e(true));
        self::assertSame('', e(false));
    }

    public function testRefusesAnArray(): void
    {
        $this->expectException(\TypeError::class);
        /** @phpstan-ignore-next-line argument.type -- the refusal is the assertion. */
        e(['a']);
    }
}
