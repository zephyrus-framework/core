<?php

declare(strict_types=1);

namespace Zephyrus\FileSystem;

/**
 * Resolves an untrusted relative path under a trusted root, refusing `..`, NUL bytes and links that lead outside.
 *
 * @internal
 */
final class SafePath
{
    private const string STREAM_WRAPPER_URL = '~^(?:[a-zA-Z0-9+.-]{2,}://|data:)~';

    /** Returns the canonical path, or null when $relativePath is not a readable path inside $root. */
    public static function within(string $root, string $relativePath): ?string
    {
        if (!self::isSafeRelativePath($relativePath) || $root === '' || self::holdsNulByte($root)) {
            return null;
        }

        $trimmedRoot = rtrim($root, '/\\');
        $realRoot = @realpath($trimmedRoot === '' ? $root : $trimmedRoot);
        if ($realRoot === false) {
            return null;
        }

        $realPath = @realpath($trimmedRoot . '/' . ltrim($relativePath, '/\\'));
        if ($realPath === false || !@is_readable($realPath)) {
            return null;
        }

        $prefix = rtrim($realRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;

        return str_starts_with($realPath, $prefix) && $realPath !== $prefix ? $realPath : null;
    }

    /** Returns whether the path is a stream wrapper URL (`scheme://`, `data:`) rather than a local path. */
    public static function isStreamWrapperUrl(string $path): bool
    {
        return preg_match(self::STREAM_WRAPPER_URL, $path) === 1;
    }

    /** Returns the scheme of a stream wrapper URL as written (`phar://`, `data:`), or null for a local path. */
    public static function streamWrapperScheme(string $path): ?string
    {
        return preg_match(self::STREAM_WRAPPER_URL, $path, $match) === 1 ? $match[0] : null;
    }

    /** Returns whether the path holds a NUL byte, which no file name can. */
    public static function holdsNulByte(string $path): bool
    {
        return str_contains($path, "\0");
    }

    /** Returns whether the path is a regular file, false when it holds a NUL byte. */
    public static function isFile(string $path): bool
    {
        return !self::holdsNulByte($path) && @is_file($path);
    }

    /** Returns whether the path is a directory, false when it holds a NUL byte. */
    public static function isDirectory(string $path): bool
    {
        return !self::holdsNulByte($path) && @is_dir($path);
    }

    /** Returns whether the path is readable, false when it holds a NUL byte. */
    public static function isReadable(string $path): bool
    {
        return !self::holdsNulByte($path) && @is_readable($path);
    }

    /** Returns whether the path is non-empty and free of NUL bytes and `..` segments; links are not checked. */
    public static function isSafeRelativePath(string $relativePath): bool
    {
        if ($relativePath === '' || str_contains($relativePath, "\0")) {
            return false;
        }

        foreach ((array) preg_split('#[/\\\\]+#', $relativePath) as $segment) {
            if ((string) $segment === '..') {
                return false;
            }
        }

        return true;
    }
}
