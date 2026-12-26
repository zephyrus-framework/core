<?php

declare(strict_types=1);

namespace Zephyrus\Localization;

/** Merges the catalogs of several loaders key by key, later loaders winning. */
final class FallbackLocaleLoader implements LocaleLoaderInterface
{
    /** @param LocaleLoaderInterface[] $loaders */
    public function __construct(private readonly array $loaders)
    {
    }

    /**
     * @return array<string, mixed>
     */
    public function load(string $locale): array
    {
        $catalog = [];

        foreach ($this->loaders as $loader) {
            $catalog = array_replace_recursive($catalog, $loader->load($locale));
        }

        return $catalog;
    }
}
