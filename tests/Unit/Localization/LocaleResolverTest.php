<?php

declare(strict_types=1);

namespace Tests\Unit\Localization;

use PHPUnit\Framework\TestCase;
use Zephyrus\Localization\LocaleResolver;

final class LocaleResolverTest extends TestCase
{
    private LocaleResolver $resolver;

    protected function setUp(): void
    {
        $this->resolver = new LocaleResolver();
    }

    public function testReturnsDefaultWhenBothInputsNull(): void
    {
        self::assertSame('en', $this->resolver->resolve(null, null, 'en'));
    }

    public function testReturnsCustomDefaultWhenBothInputsNull(): void
    {
        self::assertSame('fr', $this->resolver->resolve(null, null, 'fr'));
    }

    public function testReturnsDefaultWhenHeaderIsEmptyString(): void
    {
        self::assertSame('en', $this->resolver->resolve(null, '', 'en'));
    }

    public function testReturnsDefaultWhenHeaderIsWhitespace(): void
    {
        self::assertSame('en', $this->resolver->resolve(null, '   ', 'en'));
    }

    public function testRequestedLocaleTakesPriorityOverHeader(): void
    {
        self::assertSame('fr', $this->resolver->resolve('fr', 'en', 'en'));
    }

    public function testRequestedLocaleIsNormalized(): void
    {
        self::assertSame('fr-CA', $this->resolver->resolve('FR-ca', null, 'en'));
    }

    public function testRequestedLocaleUnderscoreNormalized(): void
    {
        self::assertSame('fr-CA', $this->resolver->resolve('fr_CA', null, 'en'));
    }

    public function testRequestedLocaleWithNullHeader(): void
    {
        self::assertSame('de', $this->resolver->resolve('de', null, 'en'));
    }

    public function testQValueOrderingPicksHighestQuality(): void
    {
        self::assertSame('en', $this->resolver->resolve(null, 'fr;q=0.5, en;q=1.0', 'de'));
    }

    public function testImplicitQValueOfOneBeatsExplicitLower(): void
    {
        self::assertSame('fr', $this->resolver->resolve(null, 'de;q=0.9, fr', 'en'));
    }

    public function testMultipleCandidatesOrderedCorrectly(): void
    {
        self::assertSame('fr', $this->resolver->resolve(null, 'en;q=0.7, fr;q=0.9, de;q=0.8', 'es'));
    }

    public function testQZeroCandidateIsIgnoredAsNotAcceptable(): void
    {
        self::assertSame('en', $this->resolver->resolve(null, 'fr;q=0, en;q=0.8', 'de'));
    }

    public function testWildcardFallsBackToDefaultBasedOnQOrdering(): void
    {
        self::assertSame('en', $this->resolver->resolve(null, '*, fr;q=0.8', 'en', ['en', 'fr']));
    }

    public function testWildcardWithQZeroIsIgnored(): void
    {
        self::assertSame('fr', $this->resolver->resolve(null, '*;q=0, fr;q=0.8', 'en', ['en', 'fr']));
    }

    public function testFiltersToSupportedLocales(): void
    {
        self::assertSame('fr', $this->resolver->resolve(null, 'de, es, fr', 'en', ['en', 'fr']));
    }

    public function testReturnsDefaultWhenNoCandidateIsSupported(): void
    {
        self::assertSame('en', $this->resolver->resolve(null, 'de, es', 'en', ['en', 'fr']));
    }

    public function testNoSupportedListAcceptsAnyCandidate(): void
    {
        self::assertSame('de', $this->resolver->resolve(null, 'de, fr', 'en'));
    }

    public function testRegionalFallbackFromHeaderToBaseLanguage(): void
    {
        self::assertSame('fr', $this->resolver->resolve(null, 'fr-CA', 'en', ['en', 'fr']));
    }

    public function testRegionalLocaleReturnedDirectlyWhenInSupportedList(): void
    {
        self::assertSame('fr-CA', $this->resolver->resolve(null, 'fr-CA', 'en', ['en', 'fr-CA']));
    }

    public function testRegionalFallbackInOpenMode(): void
    {
        self::assertSame('fr-CA', $this->resolver->resolve(null, 'fr-CA', 'en'));
    }

    public function testRequestedLocaleRegionalFallbackWhenBaseIsSupported(): void
    {
        self::assertSame('fr', $this->resolver->resolve('fr-CA', null, 'en', ['en', 'fr']));
    }

    public function testRequestedLocaleNotInSupportedFallsToHeader(): void
    {
        self::assertSame('fr', $this->resolver->resolve('de', 'fr, en', 'en', ['en', 'fr']));
    }

    public function testRequestedLocaleNotSupportedNorBaseLanguageFallsToDefault(): void
    {
        self::assertSame('en', $this->resolver->resolve('es', 'de', 'en', ['en', 'fr']));
    }

    public function testDefaultFallbackWhenNothingMatches(): void
    {
        self::assertSame('en', $this->resolver->resolve(null, 'de, es', 'en', ['en', 'fr']));
    }

    public function testCustomDefaultLocaleUsedAsFallback(): void
    {
        self::assertSame('fr', $this->resolver->resolve(null, 'de', 'fr', ['en', 'fr']));
    }

    public function testRealWorldBrowserHeaderFallsToBaseLanguage(): void
    {
        self::assertSame('en', $this->resolver->resolve(
            null,
            'en-US,en;q=0.9,fr;q=0.8',
            'en',
            ['en', 'fr'],
        ));
    }

    public function testRealWorldBrowserHeaderPrefersRegionalWhenSupported(): void
    {
        self::assertSame('en-US', $this->resolver->resolve(
            null,
            'en-US,en;q=0.9,fr;q=0.8',
            'en',
            ['en-US', 'fr'],
        ));
    }

    public function testFrenchCanadianHeaderFallsToFr(): void
    {
        self::assertSame('fr', $this->resolver->resolve(
            null,
            'fr-CA,fr;q=0.9,en-US;q=0.8,en;q=0.7',
            'en',
            ['en', 'fr'],
        ));
    }

    public function testRequestedLocaleOverrideInRealWorldScenario(): void
    {
        self::assertSame('fr', $this->resolver->resolve(
            'fr',
            'de,en;q=0.9',
            'en',
            ['en', 'fr', 'de'],
        ));
    }

    public function testAMalformedRequestedLocaleIsIgnoredWithoutAnAllowlist(): void
    {
        self::assertSame('en', $this->resolver->resolve('../../etc', null, 'en', []));
    }

    public function testAMalformedRequestedLocaleFallsThroughToTheHeaderWithoutAnAllowlist(): void
    {
        self::assertSame('fr', $this->resolver->resolve('../../etc', 'fr', 'en', []));
    }

    public function testAMalformedHeaderCandidateIsSkippedWithoutAnAllowlist(): void
    {
        self::assertSame('de', $this->resolver->resolve(null, 'a/b,de;q=0.5', 'en', []));
    }

    public function testAWellFormedRegionalLocaleStillPassesWithoutAnAllowlist(): void
    {
        self::assertSame('fr-CA', $this->resolver->resolve('fr_ca', null, 'en', []));
    }
}
