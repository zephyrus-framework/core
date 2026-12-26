<?php

declare(strict_types=1);

namespace Zephyrus\Localization;

use JsonException;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use UnexpectedValueException;

/**
 * Loads locale catalogs from JSON files as a nested (not flattened) array.
 *
 * Subdirectories of {basePath}/{locale}/ are read too.
 * The locale must be a well-formed tag and its directory or file must resolve inside $basePath, else load() returns [].
 */
final class JsonLocaleLoader implements LocaleLoaderInterface
{
    public function __construct(
        private readonly string $basePath,
    ) {
    }

    /**
     * Returns the catalog for $locale, or an empty array when none exists or the locale is refused.
     *
     * @return array<string, mixed>
     *
     * @throws LocalizationException When a catalog is unreadable, invalid JSON, or not a JSON object or array.
     */
    public function load(string $locale): array
    {
        if (!self::isWellFormedLocale($locale)) {
            return [];
        }

        $base = rtrim($this->basePath, DIRECTORY_SEPARATOR);
        $candidates = $this->localeCandidates($locale);

        foreach ($candidates as $candidate) {
            $dir = $base . DIRECTORY_SEPARATOR . $candidate;
            if (is_dir($dir) && $this->isContainedIn($dir, $base)) {
                return $this->loadDirectory($dir);
            }
        }

        foreach ($candidates as $candidate) {
            $file = $base . DIRECTORY_SEPARATOR . $candidate . '.json';
            if (is_file($file) && $this->isContainedIn($file, $base)) {
                return $this->loadFile($file);
            }
        }

        return [];
    }

    /** Whether $locale, surrounding spaces and tabs ignored, is a tag: no path separator, dot or NUL passes. */
    public static function isWellFormedLocale(string $locale): bool
    {
        return LocaleTag::isWellFormed(trim($locale, " \t"));
    }

    /** Symbolic links are collapsed first, and an unresolvable path is never contained. */
    private function isContainedIn(string $path, string $base): bool
    {
        $realBase = realpath($base);
        $realPath = realpath($path);

        if ($realBase === false || $realPath === false) {
            return false;
        }

        $realBase = rtrim($realBase, DIRECTORY_SEPARATOR);

        return str_starts_with($realPath, $realBase . DIRECTORY_SEPARATOR);
    }

    /**
     * @return array<string, mixed>
     */
    private function loadDirectory(string $directory): array
    {
        $merged = [];
        $files = $this->findJsonFiles($directory);
        sort($files, SORT_STRING);

        foreach ($files as $file) {
            $decoded = $this->loadFile($file);
            $merged = array_replace_recursive($merged, $decoded);
        }

        return $merged;
    }

    /**
     * @return array<string, mixed>
     */
    private function loadFile(string $path): array
    {
        $content = file_get_contents($path);
        if ($content === false) {
            throw LocalizationException::unreadableFile($path);
        }

        try {
            /** @var mixed $decoded */
            $decoded = json_decode($content, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw LocalizationException::invalidJson($path, $exception);
        }

        if (!is_array($decoded)) {
            throw LocalizationException::invalidFormat($path);
        }

        return $decoded;
    }

    /**
     * @return string[]
     */
    private function findJsonFiles(string $directory): array
    {
        $files = [];

        try {
            $iterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($directory, RecursiveDirectoryIterator::SKIP_DOTS),
                RecursiveIteratorIterator::LEAVES_ONLY,
            );

            /** @var \SplFileInfo $fileInfo */
            foreach ($iterator as $fileInfo) {
                if ($fileInfo->isFile() && strtolower($fileInfo->getExtension()) === 'json') {
                    $files[] = $fileInfo->getRealPath();
                }
            }
        } catch (UnexpectedValueException $exception) {
            // The SPL message embeds the absolute path; only the directory name is reported.
            throw LocalizationException::unreadableDirectory(basename($directory), $exception);
        }

        return $files;
    }

    /** @return string[] */
    private function localeCandidates(string $locale): array
    {
        $locale = trim($locale);
        if ($locale === '') {
            return [];
        }

        $canonical = LocaleTag::canonical($locale);
        $candidates = [$locale, $canonical, str_replace('-', '_', $canonical)];

        if (str_contains($locale, '-')) {
            [$language, $region] = array_pad(explode('-', $locale, 2), 2, '');
            $languageLower = strtolower($language);
            $regionUpper = strtoupper($region);
            $regionLower = strtolower($region);

            $upperRegion = $region === '' ? $languageLower : $languageLower . '-' . $regionUpper;
            $lowerRegion = $region === '' ? $languageLower : $languageLower . '-' . $regionLower;

            $candidates[] = $upperRegion;
            $candidates[] = str_replace('-', '_', $upperRegion);
            $candidates[] = $lowerRegion;
            $candidates[] = str_replace('-', '_', $lowerRegion);
        }

        return array_values(array_unique($candidates));
    }
}
