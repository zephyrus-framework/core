<?php

declare(strict_types=1);

namespace Zephyrus\Rendering;

use Zephyrus\FileSystem\SafePath;

/**
 * Builds cache-busted asset URLs and embeds asset files from the public directory.
 *
 * The path is untrusted: `..`, NUL bytes and files resolving outside the public directory are refused.
 */
final class Asset
{
    private string $publicDirectory;
    private string $hashAlgo;

    /** @var array<string, string> */
    private array $hashCache = [];

    /**
     * @param string $publicDirectory Absolute path to the public assets directory.
     */
    public function __construct(string $publicDirectory, string $hashAlgo = 'md5')
    {
        $this->publicDirectory = rtrim($publicDirectory, '/\\');
        $this->hashAlgo = $hashAlgo;
    }

    /**
     * Appends a content hash `v=` parameter; the path comes back unchanged when the file is missing or refused.
     *
     * @param string $path Relative to the public directory, e.g. '/css/app.css'.
     */
    public function url(string $path): string
    {
        $hash = $this->computeHash($path);
        if ($hash === null) {
            return $path;
        }

        $separator = str_contains($path, '?') ? '&' : '?';
        return $path . $separator . 'v=' . $hash;
    }

    /** Returns the file's raw contents, unescaped, or '' when it is missing or refused. */
    public function embed(string $path): string
    {
        $filePath = $this->resolve($path);
        if ($filePath === null) {
            return '';
        }

        $content = @file_get_contents($filePath);
        return $content !== false ? $content : '';
    }

    /** Whether the asset exists; false for a refused path. */
    public function exists(string $path): bool
    {
        return $this->resolve($path) !== null;
    }

    private function resolve(string $path): ?string
    {
        // parse_url() returns false on malformed input: SafePath then judges the raw path.
        $parsed = parse_url($path, PHP_URL_PATH);
        $cleanPath = is_string($parsed) ? $parsed : $path;
        $filePath = SafePath::within($this->publicDirectory, $cleanPath);

        return $filePath !== null && is_file($filePath) ? $filePath : null;
    }

    private function computeHash(string $path): ?string
    {
        if (isset($this->hashCache[$path])) {
            return $this->hashCache[$path];
        }

        $filePath = $this->resolve($path);
        if ($filePath === null) {
            return null;
        }

        $hash = @hash_file($this->hashAlgo, $filePath);
        if ($hash === false) {
            return null;
        }

        $short = substr($hash, 0, 8);
        $this->hashCache[$path] = $short;

        return $short;
    }
}
