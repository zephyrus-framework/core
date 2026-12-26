<?php

declare(strict_types=1);

namespace Zephyrus\FileSystem;

/**
 * A file of the local disk; a failed operation throws FileSystemException.
 *
 * The path is used as given, `..` included: never build it from request input.
 * A write never follows a link at the path itself, but it does follow a link among its parent directories.
 * An existing file in a sticky directory such as /tmp is refused when it belongs to neither that directory's owner
 * nor the process user.
 */
final class File extends FileSystemNode
{
    /** Widest mode of a file this class creates; the umask can only narrow it. */
    public const int DEFAULT_PERMISSIONS = 0644;

    private const int FILE_TYPE_MASK = 0o170000;
    private const int REGULAR_FILE_TYPE = 0o100000;
    private const int SYMBOLIC_LINK_TYPE = 0o120000;
    private const int DIRECTORY_TYPE = 0o040000;
    private const int STICKY_BIT = 0o1000;
    private const int PERMISSION_BITS = 0o777;
    private const string TEMPORARY_PREFIX = '.zephyrus-';
    private const int LOCK_RETRY_FIRST_DELAY_NANOSECONDS = 1_000_000;
    private const int LOCK_RETRY_MAX_DELAY_NANOSECONDS = 20_000_000;

    private static ?int $createdFileOwner = null;

    /**
     * Creates the file and its missing parent directories, replacing the content of an existing file.
     *
     * @throws FileSystemException when the path is refused or the file cannot be written.
     */
    public static function create(string $path, string $content = ''): self
    {
        self::assertPlainFilePath($path);
        $dir = dirname($path);
        NativeFileSystem::ensureDirectory($dir, 0755, 'create directory for', $path);

        self::replaceContent($path, self::contentWriter($content), self::failure('create file', $path));

        return new self($path);
    }

    /**
     * Returns the whole content.
     *
     * @throws FileSystemException when the file is missing or cannot be read.
     */
    public function read(): string
    {
        $this->assertExists();

        $content = file_get_contents($this->path);
        if ($content === false) {
            throw FileSystemException::notReadable($this->path);
        }

        return $content;
    }

    /**
     * Replaces the content, creating the file when it is missing, but not its parent directory.
     *
     * @throws FileSystemException when the path is refused or the file cannot be written.
     */
    public function write(string $content): void
    {
        self::assertPlainFilePath($this->path);
        self::replaceContent($this->path, self::contentWriter($content), self::failure('write to', $this->path));
    }

    /**
     * Appends under an exclusive flock(), creating the file when it is missing; a symbolic link is refused.
     * A writer that takes no such lock, such as file_put_contents() with FILE_APPEND, can still lose lines.
     *
     * @param float $lockWaitSeconds Longest total wait for the locks, finite and zero or more.
     * @throws \InvalidArgumentException when $lockWaitSeconds is negative, NAN or infinite.
     * @throws FileSystemException when the path is refused, the file cannot be written, or a lock is not acquired in
     *         time: any process that can open the file can hold it.
     */
    public function append(string $content, float $lockWaitSeconds = 10.0): void
    {
        if (!is_finite($lockWaitSeconds) || $lockWaitSeconds < 0.0) {
            throw new \InvalidArgumentException(sprintf(
                'Lock wait must be a finite number of seconds, zero or more: %g',
                $lockWaitSeconds,
            ));
        }
        self::assertPlainFilePath($this->path);
        $deadline = hrtime(true) + (int) min($lockWaitSeconds * 1e9, 1e18);
        self::appendContent($this->path, $content, $deadline, $lockWaitSeconds);
    }

    /**
     * Returns the size in bytes.
     *
     * @throws FileSystemException when the file does not exist.
     */
    public function size(): int
    {
        $this->assertExists();

        $size = filesize($this->path);
        if ($size === false) {
            throw FileSystemException::operationFailed('read size of', $this->path);
        }

        return $size;
    }

    /**
     * Returns the media type detected from the content, application/octet-stream when detection fails.
     *
     * @throws FileSystemException when the file does not exist.
     */
    public function mimeType(): string
    {
        $this->assertExists();

        $mime = @mime_content_type($this->path);
        return $mime !== false ? $mime : 'application/octet-stream';
    }

    /** Returns the extension without its dot, in the case it is written, or an empty string. */
    public function extension(): string
    {
        return pathinfo($this->path, PATHINFO_EXTENSION);
    }

    /** Returns the hash of the content, in hexadecimal. */
    public function hash(string $algo = 'sha256'): string
    {
        $this->assertExists();

        $hash = hash_file($algo, $this->path);
        if ($hash === false) {
            throw FileSystemException::operationFailed('hash', $this->path);
        }

        return $hash;
    }

    /**
     * Copies the file, replacing the content of an existing destination, whose mode is kept.
     * A new copy never has a wider mode than its source, {@see self::DEFAULT_PERMISSIONS} or the umask allow.
     *
     * @throws FileSystemException when the source is not a readable regular file, the destination is refused or is the
     *         source itself, or copying fails.
     */
    public function copy(string $destination): self
    {
        self::assertPlainFilePath($destination);
        $this->assertExists();
        if (!@is_file($this->path)) {
            throw FileSystemException::notARegularFile($this->path);
        }
        $source = @fopen($this->path, 'r');
        if ($source === false) {
            throw FileSystemException::notReadable($this->path);
        }

        try {
            $sourceStat = fstat($source);
            if ($sourceStat === false || !self::isOfType($sourceStat, self::REGULAR_FILE_TYPE)) {
                throw FileSystemException::notARegularFile($this->path);
            }

            $dir = dirname($destination);
            NativeFileSystem::ensureDirectory($dir, 0755, 'create directory for', $destination);

            self::replaceContent(
                $destination,
                static function ($handle) use ($source): bool {
                    error_clear_last();

                    return @stream_copy_to_stream($source, $handle) !== false;
                },
                self::transferFailure('copy', $this->path, $destination),
                $sourceStat['mode'],
                function (array $existing) use ($sourceStat, $destination): void {
                    if (self::isSameFile($sourceStat, $existing)) {
                        throw FileSystemException::copyOntoItself($this->path, $destination);
                    }
                },
            );
        } finally {
            fclose($source);
        }

        return new self($destination);
    }

    /**
     * Renames the file, creating missing parent directories and replacing an existing destination.
     *
     * @throws FileSystemException when either path is refused, the source does not exist, or moving fails.
     */
    public function move(string $destination): self
    {
        self::assertLocalPath($this->path);
        self::assertPlainFilePath($destination);
        $this->assertExists();

        $dir = dirname($destination);
        NativeFileSystem::ensureDirectory($dir, 0755, 'create directory for', $destination);

        error_clear_last();
        if (!@rename($this->path, $destination)) {
            throw FileSystemException::transferFailed(
                'move',
                $this->path,
                $destination,
                NativeFileSystem::lastError(),
            );
        }

        return new self($destination);
    }

    /**
     * Deletes the file; a missing one and a broken symbolic link are left as they are.
     *
     * @throws FileSystemException when the path is refused or hidden by open_basedir, or deletion fails.
     */
    public function delete(): void
    {
        self::assertLocalPath($this->path);
        if (!$this->exists()) {
            NativeFileSystem::assertNotRestricted('delete', $this->path);
            return;
        }

        if (!@unlink($this->path)) {
            throw FileSystemException::operationFailed('delete', $this->path);
        }
    }

    /**
     * Returns the lines, without their line breaks unless $trimNewlines is false.
     *
     * @return string[]
     * @throws FileSystemException when the file is missing or cannot be read.
     */
    public function lines(bool $trimNewlines = true): array
    {
        $this->assertExists();

        $flags = FILE_IGNORE_NEW_LINES;
        if (!$trimNewlines) {
            $flags = 0;
        }

        $lines = file($this->path, $flags);
        if ($lines === false) {
            throw FileSystemException::notReadable($this->path);
        }

        return $lines;
    }

    /**
     * A last segment that is empty, "." or ".." names a directory.
     *
     * @throws FileSystemException
     */
    private static function assertPlainFilePath(string $path): void
    {
        self::assertLocalPath($path);
        if (preg_match('~(?:^|/)\.{0,2}$~D', $path) === 1) {
            throw FileSystemException::notAFileName($path);
        }
    }

    /**
     * @return \Closure(resource): bool
     */
    private static function contentWriter(string $content): \Closure
    {
        return static function ($handle) use ($content): bool {
            error_clear_last();

            return @fwrite($handle, $content) === strlen($content);
        };
    }

    /**
     * @return \Closure(?string=): FileSystemException
     */
    private static function failure(string $operation, string $path): \Closure
    {
        return static fn (?string $reason = null): FileSystemException
            => FileSystemException::operationFailed($operation, $path, reason: $reason);
    }

    /**
     * @return \Closure(?string=): FileSystemException
     */
    private static function transferFailure(string $operation, string $source, string $destination): \Closure
    {
        return static fn (?string $reason = null): FileSystemException
            => FileSystemException::transferFailed($operation, $source, $destination, $reason);
    }

    /**
     * @param \Closure(resource): bool $write Writes the new content into an empty file.
     * @param \Closure(?string=): FileSystemException $failure
     * @param (\Closure(array{dev: int, ino: int}): void)|null $refuseExisting Throws to leave an existing file alone.
     * @throws FileSystemException
     */
    private static function replaceContent(
        string $path,
        \Closure $write,
        \Closure $failure,
        int $mode = self::DEFAULT_PERMISSIONS,
        ?\Closure $refuseExisting = null,
    ): void {
        $handle = self::openInPlace($path, $failure, refuseLink: false);
        if ($handle === null) {
            self::createThroughTemporary($path, $write, $failure, replace: true, mode: $mode);
            return;
        }

        try {
            $existing = fstat($handle);
            if ($existing === false) {
                throw $failure();
            }
            if ($refuseExisting !== null) {
                $refuseExisting($existing);
            }
            error_clear_last();
            if (!ftruncate($handle, 0) || !$write($handle)) {
                throw $failure(NativeFileSystem::lastError());
            }
        } finally {
            fclose($handle);
        }
    }

    /**
     * @throws FileSystemException
     */
    private static function appendContent(string $path, string $content, int $deadline, float $lockWaitSeconds): void
    {
        $failure = self::failure('append to', $path);
        $handle = self::openInPlace($path, $failure, refuseLink: true);
        if ($handle === null) {
            $writer = self::contentWriter($content);
            // A thread-safe build resolves the new path of link(), following a link planted there.
            if (!PHP_ZTS && self::createThroughTemporary($path, $writer, $failure, replace: false)) {
                return;
            }
            // Appenders that would replace a missing file take turns under the directory lock.
            $directory = self::lockDirectory(dirname($path), $deadline, $lockWaitSeconds);
            try {
                $handle = self::openInPlace($path, $failure, refuseLink: true);
                if ($handle === null) {
                    self::createThroughTemporary($path, $writer, $failure, replace: true);
                    return;
                }
            } finally {
                if ($directory !== null) {
                    flock($directory, LOCK_UN);
                    fclose($directory);
                }
            }
        }

        try {
            if (!self::appendUnderLock($handle, $content, $deadline, $lockWaitSeconds, $path)) {
                throw $failure(NativeFileSystem::lastError());
            }
        } finally {
            fclose($handle);
        }
    }

    /**
     * @return resource|null Null when it is not a directory or cannot be opened or locked.
     * @throws FileSystemException if the lock is not acquired in time.
     */
    private static function lockDirectory(string $directory, int $deadline, float $lockWaitSeconds)
    {
        // The pre-check avoids opening a non-directory; the non-blocking open covers a swap after it.
        clearstatcache(true, $directory);
        if (!@is_dir($directory)) {
            return null;
        }
        $handle = @fopen($directory, 'rn');
        if ($handle === false) {
            return null;
        }
        $locked = false;
        try {
            $stat = fstat($handle);
            if ($stat === false || !self::isOfType($stat, self::DIRECTORY_TYPE)) {
                return null;
            }
            $locked = self::lockUntil(
                $handle,
                $deadline,
                static fn(): FileSystemException => FileSystemException::directoryLockTimedOut($directory, $lockWaitSeconds),
            );
        } finally {
            if (!$locked) {
                fclose($handle);
            }
        }
        if (!$locked) {
            return null;
        }

        return $handle;
    }

    /**
     * @param resource $handle
     * @param \Closure(): FileSystemException $timedOut
     * @return bool False on a failure other than a held lock.
     * @throws FileSystemException
     */
    private static function lockUntil($handle, int $deadline, \Closure $timedOut): bool
    {
        $delay = self::LOCK_RETRY_FIRST_DELAY_NANOSECONDS;
        while (true) {
            $wouldBlock = 0;
            if (flock($handle, LOCK_EX | LOCK_NB, $wouldBlock)) {
                return true;
            }
            if ($wouldBlock !== 1) {
                return false;
            }
            $remaining = $deadline - hrtime(true);
            if ($remaining <= 0) {
                throw $timedOut();
            }
            usleep(max(1, intdiv(min($delay, $remaining), 1000)));
            $delay = min($delay * 2, self::LOCK_RETRY_MAX_DELAY_NANOSECONDS);
        }
    }

    /**
     * @param resource $handle
     * @throws FileSystemException if the lock is not acquired in time.
     */
    private static function appendUnderLock($handle, string $content, int $deadline, float $lockWaitSeconds, string $path): bool
    {
        error_clear_last();
        $locked = self::lockUntil(
            $handle,
            $deadline,
            static fn(): FileSystemException => FileSystemException::fileLockTimedOut($path, $lockWaitSeconds),
        );
        if (!$locked) {
            return false;
        }
        try {
            return fseek($handle, 0, SEEK_END) === 0
                && @fwrite($handle, $content) === strlen($content)
                && fflush($handle);
        } finally {
            flock($handle, LOCK_UN);
        }
    }

    /**
     * Never creates the file nor follows a link: null when the path is absent or is a link to replace.
     *
     * @param \Closure(?string=): FileSystemException $failure
     * @return resource|null
     * @throws FileSystemException
     */
    private static function openInPlace(string $path, \Closure $failure, bool $refuseLink)
    {
        for ($attempt = 1; ; $attempt++) {
            clearstatcache(true, $path);
            $named = @lstat($path);
            if ($named === false) {
                return null;
            }
            if (self::isOfType($named, self::SYMBOLIC_LINK_TYPE)) {
                if ($refuseLink) {
                    throw FileSystemException::symbolicLinkRefused($path);
                }
                return null;
            }
            if (!self::isOfType($named, self::REGULAR_FILE_TYPE)) {
                throw FileSystemException::notARegularFile($path);
            }

            error_clear_last();
            $handle = @fopen($path, 'r+');
            if ($handle !== false) {
                break;
            }
            $reason = NativeFileSystem::lastError();
            clearstatcache(true, $path);
            $now = @lstat($path);
            if ($attempt === 2 || ($now !== false && self::isSameFile($named, $now))) {
                throw @is_readable($path) ? $failure($reason) : FileSystemException::notReadableForSafeWrite($path);
            }
        }

        try {
            if (!self::namesHandle($path, $handle)) {
                throw $failure();
            }
            self::refuseAnotherUsersFileInStickyDirectory($path, $handle, $failure);
        } catch (FileSystemException $e) {
            fclose($handle);
            throw $e;
        }

        return $handle;
    }

    /**
     * The kernel's fs.protected_regular rule covers only an open that may create the file, not this one.
     *
     * @param resource $handle
     * @param \Closure(?string=): FileSystemException $failure
     * @throws FileSystemException
     */
    private static function refuseAnotherUsersFileInStickyDirectory(string $path, $handle, \Closure $failure): void
    {
        $file = fstat($handle);
        $directory = @stat(dirname($path));
        if ($file === false || $directory === false) {
            throw $failure();
        }
        if (($directory['mode'] & self::STICKY_BIT) === 0 || $file['uid'] === $directory['uid']) {
            return;
        }
        if ($file['uid'] !== self::effectiveUserId()) {
            throw FileSystemException::belongsToAnotherUserInSharedDirectory($path);
        }
    }

    /** Without ext-posix, the owner of a file just created: the id the kernel compares. */
    private static function effectiveUserId(): ?int
    {
        if (function_exists('posix_geteuid')) {
            return posix_geteuid();
        }
        if (self::$createdFileOwner === null && function_exists('tmpfile')) {
            $handle = @tmpfile();
            $stat = $handle === false ? false : fstat($handle);
            if ($handle !== false) {
                fclose($handle);
            }
            self::$createdFileOwner = $stat === false ? null : $stat['uid'];
        }

        return self::$createdFileOwner;
    }

    /**
     * rename() replaces whatever the path names without following it; link() fails on any existing path.
     *
     * @param \Closure(resource): bool $write
     * @param \Closure(?string=): FileSystemException $failure
     * @return bool False when link() failed.
     * @throws FileSystemException
     */
    private static function createThroughTemporary(
        string $path,
        \Closure $write,
        \Closure $failure,
        bool $replace,
        int $mode = self::DEFAULT_PERMISSIONS,
    ): bool {
        $directory = dirname($path);
        error_clear_last();
        $temporary = @tempnam($directory, self::TEMPORARY_PREFIX);
        if ($temporary === false) {
            throw $failure(NativeFileSystem::lastError());
        }

        $temporaryLeft = true;
        try {
            // tempnam() falls back to the system directory when this one is unusable.
            if (dirname($temporary) !== @realpath($directory)) {
                throw $failure();
            }
            error_clear_last();
            $handle = @fopen($temporary, 'r+');
            if ($handle === false) {
                throw $failure(NativeFileSystem::lastError());
            }
            try {
                if (!self::namesHandle($temporary, $handle)) {
                    throw $failure();
                }
                if (!self::applyPermissions($temporary, $handle, $mode)) {
                    throw FileSystemException::operationFailed('set permissions on', $path);
                }
                if (!$write($handle)) {
                    throw $failure(NativeFileSystem::lastError());
                }
            } finally {
                fclose($handle);
            }

            if (!$replace) {
                return @link($temporary, $path);
            }
            error_clear_last();
            if (!@rename($temporary, $path)) {
                throw $failure(NativeFileSystem::lastError());
            }
            $temporaryLeft = false;

            return true;
        } finally {
            if ($temporaryLeft) {
                @unlink($temporary);
            }
        }
    }

    /**
     * @param resource $handle
     */
    private static function applyPermissions(string $path, $handle, int $mode): bool
    {
        $wanted = $mode & self::DEFAULT_PERMISSIONS & ~umask();
        $current = fstat($handle);
        if ($current !== false && ($current['mode'] & self::PERMISSION_BITS) === $wanted) {
            return true;
        }

        return self::namesHandle($path, $handle) && @chmod($path, $wanted);
    }

    /**
     * @param resource $handle
     */
    private static function namesHandle(string $path, $handle): bool
    {
        clearstatcache(true, $path);
        $named = @lstat($path);
        $open = fstat($handle);

        return $named !== false && $open !== false
            && self::isOfType($named, self::REGULAR_FILE_TYPE)
            && self::isSameFile($named, $open);
    }

    /**
     * @param array{mode: int} $stat
     */
    private static function isOfType(array $stat, int $type): bool
    {
        return ($stat['mode'] & self::FILE_TYPE_MASK) === $type;
    }

    /**
     * @param array{dev: int, ino: int} $first
     * @param array{dev: int, ino: int} $second
     */
    private static function isSameFile(array $first, array $second): bool
    {
        return $first['dev'] === $second['dev'] && $first['ino'] === $second['ino'];
    }
}
