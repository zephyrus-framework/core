<?php

declare(strict_types=1);

namespace Zephyrus\Core;

use InvalidArgumentException;
use Zephyrus\Core\Config\LocalizationConfig;
use Zephyrus\Http\Request;
use Zephyrus\Http\Response;
use Zephyrus\Localization\LocaleResolver;
use Zephyrus\Localization\Translator;

final readonly class Application
{
    /**
     * @param string[] $supportedLocales Locale allowlist for Accept-Language resolution. Empty = accept any.
     */
    public function __construct(
        public HttpKernel $kernel,
        public Translator $translator,
        private string $defaultLocale = 'en',
        private array $supportedLocales = [],
    ) {
    }

    public function handle(Request $request): Response
    {
        return $this->kernel->handle($request);
    }

    /**
     * @param array<string, scalar|null> $parameters
     */
    public function trans(string $key, array $parameters = [], ?string $locale = null): string
    {
        return $this->translator->trans($key, $parameters, $locale);
    }

    /**
     * Translates $key in the locale of, in order: $requestedLocale, the Accept-Language of $request, the app default.
     * With neither given, the translator's default applies; a non-empty $supportedLocales replaces the allowlist once.
     *
     * @param array<string, scalar|null> $parameters
     * @param array<array-key, string>   $supportedLocales Refused as withSupportedLocales() refuses.
     * @throws InvalidArgumentException if $supportedLocales is refused.
     */
    public function transFromRequest(
        string $key,
        array $parameters = [],
        ?Request $request = null,
        ?string $requestedLocale = null,
        array $supportedLocales = [],
    ): string {
        LocalizationConfig::assertSupportedLocalesArgument('transFromRequest', 'supportedLocales', $supportedLocales);
        $locale = $this->resolveLocaleFromRequest($request, $requestedLocale, $supportedLocales);

        return $this->translator->trans($key, $parameters, $locale);
    }

    /**
     * Resolves the locale with the same policy as transFromRequest(). Returns
     * null when neither $request nor $requestedLocale is given.
     *
     * @param array<array-key, string> $supportedLocales Per-call allowlist override, refused as withSupportedLocales() refuses.
     * @throws InvalidArgumentException if $supportedLocales is refused.
     */
    public function resolveLocaleFromRequest(
        ?Request $request = null,
        ?string $requestedLocale = null,
        array $supportedLocales = [],
    ): ?string {
        LocalizationConfig::assertSupportedLocalesArgument('resolveLocaleFromRequest', 'supportedLocales', $supportedLocales);

        if ($request === null && $requestedLocale === null) {
            return null;
        }

        $acceptLanguage = $request?->headers()->get('accept-language');
        $resolver       = new LocaleResolver();

        return $resolver->resolve(
            requestedLocale:      $requestedLocale,
            acceptLanguageHeader: $acceptLanguage,
            defaultLocale:        $this->defaultLocale,
            supportedLocales:     $supportedLocales !== []
                ? LocalizationConfig::normalizeSupportedLocales($supportedLocales)
                : $this->supportedLocales,
        );
    }
}
