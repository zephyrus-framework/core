<?php

declare(strict_types=1);

namespace Zephyrus\Upload;

use Closure;
use finfo;

/**
 * Checks an upload against its real bytes and stores it under a destination root.
 *
 * With no allowlist, every type is accepted: set both $allowedExtensions and $allowedMimeTypes.
 * The type and the size the client declares are ignored: both are read from the file itself.
 * A `..` segment and a link that leads out of the root are refused; so is an existing file, by default.
 */
final class Uploader
{
    /** Windows reserves these names with any extension. */
    private const string DEVICE_NAME_PATTERN =
        '/^(?:CONIN\$|CONOUT\$|CON|PRN|AUX|NUL|(?:COM|LPT)[1-9\x{B9}\x{B2}\x{B3}])$/iu';

    /** Types that run script when served back (HTML, SVG, XML, PHP, shell scripts) are absent on purpose. */
    private const array MIME_EXTENSIONS = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/gif' => 'gif',
        'image/webp' => 'webp',
        'image/avif' => 'avif',
        'image/bmp' => 'bmp',
        'image/tiff' => 'tiff',
        'image/x-icon' => 'ico',
        'image/vnd.microsoft.icon' => 'ico',
        'application/pdf' => 'pdf',
        'text/plain' => 'txt',
        'text/csv' => 'csv',
        'text/markdown' => 'md',
        'application/json' => 'json',
        'application/zip' => 'zip',
        'application/gzip' => 'gz',
        'application/x-tar' => 'tar',
        'audio/mpeg' => 'mp3',
        'audio/ogg' => 'ogg',
        'audio/wav' => 'wav',
        'audio/x-wav' => 'wav',
        'video/mp4' => 'mp4',
        'video/webm' => 'webm',
        'video/quicktime' => 'mov',
        'application/msword' => 'doc',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx',
        'application/vnd.ms-excel' => 'xls',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => 'xlsx',
        'application/vnd.ms-powerpoint' => 'ppt',
        'application/vnd.openxmlformats-officedocument.presentationml.presentation' => 'pptx',
        'application/vnd.oasis.opendocument.text' => 'odt',
        'application/vnd.oasis.opendocument.spreadsheet' => 'ods',
        'font/woff' => 'woff',
        'font/woff2' => 'woff2',
        'font/ttf' => 'ttf',
        'font/otf' => 'otf',
    ];

    /** Not exhaustive: extensions a server commonly runs through a handler mapping. */
    private const array EXECUTABLE_EXTENSIONS = [
        'php', 'php3', 'php4', 'php5', 'php6', 'php7', 'php8', 'phtml', 'phtm', 'pht', 'phps', 'phar',
        'cgi', 'fcgi', 'pl', 'py', 'shtml', 'shtm', 'stm', 'asp', 'aspx', 'jsp', 'jspx',
    ];

    /** @var array<string, list<string>> */
    private const array TARGET_NAME_ALIASES = [
        'image/jpeg' => ['jpeg', 'jpe'],
        'image/tiff' => ['tif'],
        'text/plain' => ['md', 'csv'],
        'text/markdown' => ['markdown'],
    ];

    /** @var array<string, string> */
    private array $mimeExtensions;

    /** @var Closure(string, string): bool */
    private Closure $fileMover;

    /**
     * @param string[] $allowedExtensions Checked against every extension of the client's name and of $targetName; empty
     *        skips this check.
     * @param string[] $allowedMimeTypes Checked against the type detected from the bytes; empty accepts any.
     * @param int|null $maxSizeBytes Checked against the real size of the file; null for no limit.
     * @param Closure|null $fileMover fn(string $source, string $destination): bool; the default accepts only a
     *        genuine HTTP upload.
     * @param array<string, string> $mimeExtensionMap Detected type to stored extension, over the built-in map.
     */
    public function __construct(
        private string $destinationRoot,
        private array $allowedExtensions = [],
        private array $allowedMimeTypes = [],
        private ?int $maxSizeBytes = null,
        ?Closure $fileMover = null,
        array $mimeExtensionMap = [],
        private bool $overwriteExisting = false,
    ) {
        $this->allowedExtensions = array_values(array_filter(array_map(static function (string $extension): string {
            return ltrim(strtolower(trim($extension)), '.');
        }, $this->allowedExtensions), static fn (string $extension): bool => $extension !== ''));

        $this->allowedMimeTypes = array_values(array_filter(array_map(static function (string $mimeType): string {
            return strtolower(trim($mimeType));
        }, $this->allowedMimeTypes), static fn (string $mimeType): bool => $mimeType !== ''));

        $normalizedMap = [];
        foreach ($mimeExtensionMap as $mimeType => $extension) {
            $normalizedMap[strtolower(trim($mimeType))] = ltrim(strtolower(trim($extension)), '.');
        }
        $this->mimeExtensions = array_replace(self::MIME_EXTENSIONS, $normalizedMap);

        $this->fileMover = $fileMover ?? static function (string $source, string $destination): bool {
            if (!is_uploaded_file($source)) {
                throw UploadException::notAnUploadedFile($source);
            }

            return move_uploaded_file($source, $destination);
        };
    }

    /**
     * Stores the uploads in order and returns their relative paths; a failure leaves the earlier files in place.
     *
     * @param list<FileUpload> $files
     * @return list<string>
     * @throws UploadException On the first refusal or move failure.
     */
    public function storeMany(array $files, ?string $subDirectory = null): array
    {
        $paths = [];

        foreach ($files as $file) {
            $paths[] = $this->store($file, $subDirectory);
        }

        return $paths;
    }

    /**
     * Checks the upload, stores it and returns its path relative to the root.
     * A generated name is random, with no extension when the client's name has none.
     *
     * @param string|null $subDirectory Created when missing.
     * @param string|null $targetName Your code's, never the client's, and fitting the detected type. Null: random.
     * @throws UploadException When the upload, the sub-directory or the name is refused, or the file cannot be stored.
     */
    public function store(FileUpload $file, ?string $subDirectory = null, ?string $targetName = null): string
    {
        $file->assertValid();
        $sniffedMimeType = $this->sniffMimeType($file);
        $this->assertConstraints($file, $sniffedMimeType);

        $normalizedSubDir = $subDirectory !== null ? $this->normalizeSubDirectory($subDirectory) : null;
        $absoluteDir = $this->resolveDirectory($normalizedSubDir);
        $this->assertContainedAncestor($absoluteDir);
        $this->ensureDirectory($absoluteDir);
        $absoluteDir = $this->assertContainedDirectory($absoluteDir);

        $name = $targetName !== null
            ? $this->validateTargetName($targetName, $sniffedMimeType)
            : $this->generateName($file, $sniffedMimeType);

        $absolutePath = $absoluteDir . DIRECTORY_SEPARATOR . $name;

        if (!$this->overwriteExisting && file_exists($absolutePath)) {
            throw UploadException::destinationAlreadyExists($absolutePath);
        }

        if (!($this->fileMover)($file->tmpPath, $absolutePath)) {
            throw UploadException::moveFileFailed($file->tmpPath, $absolutePath);
        }

        return $normalizedSubDir !== null && $normalizedSubDir !== ''
            ? $normalizedSubDir . '/' . $name
            : $name;
    }

    private function assertConstraints(FileUpload $file, string $sniffedMimeType): void
    {
        if ($this->maxSizeBytes !== null) {
            $actualSize = $this->actualSize($file);
            if ($actualSize > $this->maxSizeBytes) {
                throw UploadException::fileTooLarge($actualSize, $this->maxSizeBytes);
            }
        }

        if ($this->allowedExtensions !== []) {
            $this->assertExtensionsAllowed($file->extensions());
        }

        if ($this->allowedMimeTypes !== [] && !in_array($sniffedMimeType, $this->allowedMimeTypes, true)) {
            throw UploadException::mimeTypeNotAllowed($sniffedMimeType, $this->allowedMimeTypes);
        }
    }

    /**
     * @throws UploadException When the temporary file is missing, unreadable, or cannot be identified.
     */
    private function sniffMimeType(FileUpload $file): string
    {
        if ($file->tmpPath === '' || !is_file($file->tmpPath) || !is_readable($file->tmpPath)) {
            throw UploadException::unreadableSource($file->tmpPath);
        }

        $sniffed = (new finfo(FILEINFO_MIME_TYPE))->file($file->tmpPath);
        if ($sniffed === false) {
            throw UploadException::mimeTypeSniffFailed($file->tmpPath);
        }

        return strtolower(trim($sniffed));
    }

    private function actualSize(FileUpload $file): int
    {
        $size = @filesize($file->tmpPath);
        if ($size === false) {
            throw UploadException::unreadableSource($file->tmpPath);
        }

        return $size;
    }

    /**
     * @param list<string> $extensions
     */
    private function assertExtensionsAllowed(array $extensions): void
    {
        if ($extensions === []) {
            throw UploadException::extensionNotAllowed('', $this->allowedExtensions);
        }

        foreach ($extensions as $extension) {
            if (!in_array($extension, $this->allowedExtensions, true)) {
                throw UploadException::extensionNotAllowed($extension, $this->allowedExtensions);
            }
        }
    }

    /**
     * @return list<string>
     */
    private function acceptedTargetExtensions(string $sniffedMimeType): array
    {
        $mapped = $this->mimeExtensions[$sniffedMimeType] ?? '';
        if ($mapped === '') {
            return [];
        }

        return array_values(array_unique([$mapped, ...(self::TARGET_NAME_ALIASES[$sniffedMimeType] ?? [])]));
    }

    /**
     * @param list<string> $extensions
     */
    private function assertExtensionsMatchType(array $extensions, string $sniffedMimeType): void
    {
        if ($extensions === []) {
            return;
        }

        $last = array_pop($extensions);
        $accepted = $this->acceptedTargetExtensions($sniffedMimeType);
        if (!in_array($last, $accepted, true)) {
            throw UploadException::extensionMismatch($last, $sniffedMimeType, $accepted);
        }

        foreach ($extensions as $extension) {
            if (in_array($extension, self::EXECUTABLE_EXTENSIONS, true)) {
                throw UploadException::executableInnerExtension($extension);
            }
        }
    }

    private function resolveDirectory(?string $normalizedSubDir): string
    {
        $root = rtrim($this->destinationRoot, '/\\');

        if ($normalizedSubDir === null || $normalizedSubDir === '') {
            return $root;
        }

        return $root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $normalizedSubDir);
    }

    /** Checked before anything is created, so that mkdir() cannot follow a symlink out of the root. */
    private function assertContainedAncestor(string $absoluteDir): void
    {
        $probe = $absoluteDir;

        while (!file_exists($probe)) {
            $parent = dirname($probe);
            if ($parent === $probe) {
                return;
            }
            $probe = $parent;
        }

        $realRoot = realpath(rtrim($this->destinationRoot, '/\\'));
        if ($realRoot === false) {
            return;
        }

        $realProbe = realpath($probe);
        $realRoot = rtrim($realRoot, DIRECTORY_SEPARATOR);

        if ($realProbe === false
            || ($realProbe !== $realRoot && !str_starts_with($realProbe, $realRoot . DIRECTORY_SEPARATOR))) {
            throw UploadException::destinationNotContained($absoluteDir);
        }
    }

    private function assertContainedDirectory(string $absoluteDir): string
    {
        $realRoot = realpath(rtrim($this->destinationRoot, '/\\'));
        $realDir = realpath($absoluteDir);

        if ($realRoot === false || $realDir === false) {
            throw UploadException::destinationNotContained($absoluteDir);
        }

        $realRoot = rtrim($realRoot, DIRECTORY_SEPARATOR);

        if ($realDir !== $realRoot && !str_starts_with($realDir, $realRoot . DIRECTORY_SEPARATOR)) {
            throw UploadException::destinationNotContained($absoluteDir);
        }

        return $realDir;
    }

    private function normalizeSubDirectory(string $subDirectory): string
    {
        $segments = (array) preg_split('#[/\\\\]+#', $subDirectory);
        $cleaned = [];

        foreach ($segments as $segment) {
            if (self::isUnsafeName((string) $segment)) {
                throw UploadException::invalidSubDirectorySegment((string) $segment);
            }

            $segment = trim((string) $segment);

            if ($segment === '' || $segment === '.') {
                continue;
            }

            if ($segment === '..') {
                throw UploadException::pathTraversalDetected($segment);
            }

            if (str_ends_with($segment, '.')) {
                throw UploadException::invalidSubDirectorySegment($segment);
            }

            $cleaned[] = $segment;
        }

        return implode('/', $cleaned);
    }

    /** Invalid UTF-8 is unsafe too: preg_match() returns false on it. */
    private static function isUnsafeName(string $name): bool
    {
        if (preg_match('/[\p{Cc}\p{Cf}\p{Zl}\p{Zp}:]/u', $name) !== 0) {
            return true;
        }

        return preg_match(self::DEVICE_NAME_PATTERN, trim(strstr($name, '.', true) ?: $name, ' ')) === 1;
    }

    private function validateTargetName(string $name, string $sniffedMimeType): string
    {
        if (self::isUnsafeName($name) || preg_match('/[. ]$/', $name) === 1) {
            throw UploadException::invalidTargetName($name);
        }

        $name = trim($name);

        if ($name === '' || $name === '.' || $name === '..') {
            throw UploadException::invalidTargetName($name);
        }

        if (str_contains($name, '/') || str_contains($name, '\\')) {
            throw UploadException::pathTraversalDetected($name);
        }

        if (str_starts_with($name, '.')) {
            throw UploadException::invalidTargetName($name);
        }

        if ($this->allowedExtensions !== []) {
            $this->assertExtensionsAllowed(self::extensionSegments($name));
        }

        $this->assertExtensionsMatchType(self::extensionSegments($name), $sniffedMimeType);

        return $name;
    }

    private function generateName(FileUpload $file, string $sniffedMimeType): string
    {
        $base = bin2hex(random_bytes(16));
        $extension = $this->storedExtension($file, $sniffedMimeType);

        return $extension !== '' ? "{$base}.{$extension}" : $base;
    }

    /** An unmapped type keeps the client's extension only when the allowlist holds it. */
    private function storedExtension(FileUpload $file, string $sniffedMimeType): string
    {
        $clientExtensions = $file->extensions();
        if ($clientExtensions === []) {
            return '';
        }

        $mapped = $this->mimeExtensions[$sniffedMimeType] ?? null;
        if ($mapped !== null && $mapped !== '') {
            return $mapped;
        }

        $last = $clientExtensions[array_key_last($clientExtensions)];

        return $this->allowedExtensions !== [] && in_array($last, $this->allowedExtensions, true) ? $last : '';
    }

    /**
     * @return list<string>
     */
    private static function extensionSegments(string $name): array
    {
        $parts = explode('.', $name);
        array_shift($parts);

        return array_values(array_filter(
            array_map(static fn (string $part): string => strtolower($part), $parts),
            static fn (string $part): bool => $part !== '',
        ));
    }

    private function ensureDirectory(string $dir): void
    {
        if (is_dir($dir)) {
            return;
        }

        if (!@mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw UploadException::directoryCreationFailed($dir);
        }
    }
}
