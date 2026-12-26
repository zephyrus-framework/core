<?php

declare(strict_types=1);

namespace Zephyrus\FileSystem;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * A directory of the local disk: creates it, lists its content and deletes it.
 *
 * The path and the glob patterns are used as given, `..` included: never build them from request input.
 */
final class Directory extends FileSystemNode
{
    /**
     * Creates the directory and its parents when missing, and returns it.
     *
     * @throws FileSystemException when the path is refused or creation fails.
     */
    public static function ensure(string $path, int $permissions = 0755): self
    {
        self::assertLocalPath($path);

        NativeFileSystem::ensureDirectory($path, $permissions, 'create directory', $path);

        return new self($path);
    }

    /**
     * Returns the files, not the subdirectories, that match a glob pattern in this directory.
     *
     * @param string $pattern A leading `*` matches no name that starts with a dot.
     * @return File[]
     * @throws FileSystemException when the directory does not exist.
     */
    public function files(string $pattern = '*'): array
    {
        $this->assertExists();

        $matches = glob($this->path . '/' . $pattern);
        if ($matches === false) {
            return [];
        }

        $files = [];
        foreach ($matches as $match) {
            if (@is_file($match)) {
                $files[] = new File($match);
            }
        }

        return $files;
    }

    /**
     * Returns the immediate subdirectories.
     *
     * @return Directory[]
     * @throws FileSystemException when the directory does not exist.
     */
    public function directories(): array
    {
        $this->assertExists();

        $dirs = [];
        $iterator = new FilesystemIterator($this->path, FilesystemIterator::SKIP_DOTS);

        foreach ($iterator as $item) {
            if ($item instanceof SplFileInfo && $item->isDir()) {
                $dirs[] = new self($item->getPathname());
            }
        }

        return $dirs;
    }

    /**
     * Returns the paths, of files and directories alike, that match a glob pattern in this directory.
     *
     * @return string[]
     */
    public function glob(string $pattern): array
    {
        $this->assertExists();

        $matches = glob($this->path . '/' . $pattern);
        return $matches !== false ? $matches : [];
    }

    /**
     * Returns the paths that match a glob pattern at every depth; subdirectories with a leading dot are not searched.
     *
     * @return string[]
     */
    public function recursiveGlob(string $pattern): array
    {
        $this->assertExists();

        $results = [];
        $this->recursiveGlobInternal($this->path, $pattern, $results);
        return $results;
    }

    /**
     * Creates the directory and its parents; an existing one is a no-op.
     *
     * @throws FileSystemException when the path is refused or creation fails.
     */
    public function create(int $permissions = 0755): void
    {
        self::assertLocalPath($this->path);

        NativeFileSystem::ensureDirectory($this->path, $permissions, 'create directory', $this->path);
    }

    /**
     * Deletes the directory, which must be empty unless $recursive; a missing one is a no-op.
     * A symbolic link, here or inside the tree, is removed without touching its target.
     *
     * @throws FileSystemException when the path is refused or hidden by open_basedir, or on the first entry that cannot
     *         be removed.
     */
    public function delete(bool $recursive = false): void
    {
        self::assertLocalPath($this->path);
        if (self::isSymlink($this->path)) {
            $link = self::withoutTrailingSegments($this->path);
            if (!@unlink($link)) {
                throw FileSystemException::operationFailed('delete symbolic link', $link);
            }
            return;
        }

        if (!$this->exists()) {
            NativeFileSystem::assertNotRestricted('delete', $this->path);
            return;
        }

        $directory = self::withoutTrailingSegments($this->path);
        if ($recursive) {
            $this->deleteRecursive($directory);
            return;
        }

        if (!@rmdir($directory)) {
            throw FileSystemException::operationFailed('delete directory', $this->path);
        }
    }

    /**
     * Returns the total size in bytes of the files at every depth.
     *
     * @throws FileSystemException when the directory does not exist.
     */
    public function size(): int
    {
        $this->assertExists();

        $total = 0;
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->path, FilesystemIterator::SKIP_DOTS),
        );

        foreach ($iterator as $item) {
            if ($item->isFile()) {
                $total += $item->getSize();
            }
        }

        return $total;
    }

    /**
     * Returns whether the directory holds nothing, not even a hidden file.
     *
     * @throws FileSystemException when the directory does not exist.
     */
    public function isEmpty(): bool
    {
        $this->assertExists();

        $iterator = new FilesystemIterator($this->path, FilesystemIterator::SKIP_DOTS);
        return !$iterator->valid();
    }

    /**
     * @throws FileSystemException naming the first entry that could not be removed.
     */
    private function deleteRecursive(string $dir): void
    {
        set_error_handler(static fn (): bool => true);
        try {
            $this->removeTree($dir);
        } catch (\RuntimeException $e) {
            throw FileSystemException::operationFailed('delete', $dir, $e);
        } finally {
            restore_error_handler();
        }
    }

    private function removeTree(string $dir): void
    {
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($iterator as $item) {
            $path = $item->getPathname();

            // isDir() follows links: a link is unlinked, never rmdir()ed, so its target survives.
            $removed = $item->isDir() && !$item->isLink() ? @rmdir($path) : @unlink($path);

            if (!$removed) {
                throw FileSystemException::operationFailed('delete', $path);
            }
        }

        if (!@rmdir($dir)) {
            throw FileSystemException::operationFailed('delete directory', $dir);
        }
    }

    /**
     * @param string[] $results
     */
    private function recursiveGlobInternal(string $dir, string $pattern, array &$results): void
    {
        $matches = glob($dir . '/' . $pattern);
        if ($matches !== false) {
            $results = array_merge($results, $matches);
        }

        $subdirs = glob($dir . '/*', GLOB_ONLYDIR);
        if ($subdirs !== false) {
            foreach ($subdirs as $subdir) {
                $this->recursiveGlobInternal($subdir, $pattern, $results);
            }
        }
    }
}
