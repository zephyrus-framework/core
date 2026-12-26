<?php

declare(strict_types=1);

namespace Zephyrus\Localization;

/**
 * Caches locale catalogs in APCu when it is enabled and debug is off.
 *
 * Growth stays bounded only if the inner loader returns [] for a locale it lacks, not a default catalog.
 */
final class CachedLocaleLoader implements LocaleLoaderInterface
{
    private readonly bool $cacheEnabled;

    /**
     * @param bool   $debug  Bypasses the cache when true.
     * @param string $prefix APCu key prefix, reserved for this loader: flush() deletes every "<prefix>:<locale>" key.
     * @param int    $ttl    Seconds, 0 for no expiry.
     */
    public function __construct(
        private readonly LocaleLoaderInterface $inner,
        private readonly bool $debug = false,
        private readonly string $prefix = 'zephyrus_locale',
        private readonly int $ttl = 0,
    ) {
        $this->cacheEnabled = !$this->debug && extension_loaded('apcu') && apcu_enabled();
    }

    /**
     * Returns the catalog for $locale, from the cache when possible.
     * Empty catalogs and non-canonical tags (fr_CA, fr-ca, FR) are never cached.
     *
     * @return array<string, mixed>
     */
    public function load(string $locale): array
    {
        if (!$this->cacheEnabled || !$this->isCacheable($locale)) {
            return $this->inner->load($locale);
        }

        $key = $this->cacheKey($locale);
        $success = false;

        /** @var mixed $cached */
        $cached = apcu_fetch($key, $success);

        if ($success && is_array($cached)) {
            return $cached;
        }

        $catalog = $this->inner->load($locale);
        if ($catalog !== []) {
            apcu_store($key, $catalog, $this->ttl);
        }

        return $catalog;
    }

    /** Deletes the cached catalogs, to call after deploying translations. No-op when caching is off. */
    public function flush(): void
    {
        if (!$this->cacheEnabled) {
            return;
        }

        /** @var \APCUIterator $iterator */
        $iterator = new \APCUIterator('#^' . preg_quote($this->prefix . ':', '#') . '[^:]*\z#');
        apcu_delete($iterator);
    }

    private function isCacheable(string $locale): bool
    {
        return LocaleTag::isWellFormed($locale) && LocaleTag::canonical($locale) === $locale;
    }

    private function cacheKey(string $locale): string
    {
        return $this->prefix . ':' . $locale;
    }
}
