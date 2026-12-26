<?php

declare(strict_types=1);

namespace Zephyrus\FileSystem;

/** Base class of File and Directory: a path and what the disk says of it. */
abstract class FileSystemNode
{
    public function __construct(
        protected readonly string $path,
    ) {
    }

    public function path(): string
    {
        return $this->path;
    }

    /** Returns whether the path exists; false, without a warning, when open_basedir hides it or a link is broken. */
    public function exists(): bool
    {
        return !SafePath::holdsNulByte($this->path) && @file_exists($this->path);
    }

    /** Returns the last segment of the path, extension included. */
    public function name(): string
    {
        return basename($this->path);
    }

    /** Returns the path of the parent directory, "." for a bare name. */
    public function parent(): string
    {
        return dirname($this->path);
    }

    /**
     * Returns the mode bits as an integer, which decoct() prints as "644".
     *
     * @throws FileSystemException when the path does not exist.
     */
    public function permissions(): int
    {
        $this->assertExists();
        return @fileperms($this->path) & 0o7777;
    }

    /**
     * Returns the modification time as a Unix timestamp.
     *
     * @throws FileSystemException when the path does not exist.
     */
    public function lastModified(): int
    {
        $this->assertExists();
        $mtime = @filemtime($this->path);
        if ($mtime === false) {
            throw FileSystemException::operationFailed('read modification time of', $this->path);
        }
        return $mtime;
    }

    /** Returns whether this process can read the path, false when it does not exist. */
    public function isReadable(): bool
    {
        return !SafePath::holdsNulByte($this->path) && @is_readable($this->path);
    }

    /** Returns whether this process can write the path, false when it does not exist. */
    public function isWritable(): bool
    {
        return !SafePath::holdsNulByte($this->path) && @is_writable($this->path);
    }

    /**
     * Refuses a path that holds a NUL byte or is a stream wrapper URL.
     *
     * @throws FileSystemException
     */
    protected static function assertLocalPath(string $path): void
    {
        if (SafePath::holdsNulByte($path)) {
            throw FileSystemException::nulByteRefused($path);
        }
        if (preg_match('~^(?:[a-zA-Z0-9+.-]{2,}://|data:)~', $path) === 1) {
            throw FileSystemException::streamWrapperRefused($path);
        }
    }

    /** Returns whether the path is a symbolic link, without a trailing "/" or "/." that would resolve it first. */
    protected static function isSymlink(string $path): bool
    {
        return @is_link(self::withoutTrailingSegments($path));
    }

    protected static function withoutTrailingSegments(string $path): string
    {
        $trimmed = preg_replace('~(?:/\.?)+$~', '', $path) ?? $path;
        return $trimmed === '' ? '/' : $trimmed;
    }

    /**
     * @throws FileSystemException when the path does not exist.
     */
    protected function assertExists(): void
    {
        if (!$this->exists()) {
            throw FileSystemException::notFound($this->path);
        }
    }
}
