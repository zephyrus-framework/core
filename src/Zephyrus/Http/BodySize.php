<?php

declare(strict_types=1);

namespace Zephyrus\Http;

use Zephyrus\Upload\FileUpload;

use function in_array;
use function ini_get;
use function ini_parse_quantity;
use function is_array;
use function is_scalar;
use function max;
use function preg_match;
use function strcspn;
use function strlen;
use function strtolower;
use function substr;
use function trim;

/**
 * Judges the size and completeness of a request body the same way for every caller.
 *
 * @internal
 */
final class BodySize
{
    /**
     * @param array<array-key, mixed> $fields The parsed body.
     * @param array<string, FileUpload|array<int, FileUpload>> $files
     */
    public static function measure(?string $contentLength, string $raw, array $fields, array $files): int
    {
        $parsedBytes = self::uploadedBytes($files);

        if ($raw === '') {
            $parsedBytes = self::add($parsedBytes, self::fieldBytes($fields));
        }

        return max(self::declared($contentLength) ?? 0, strlen($raw), $parsedBytes);
    }

    /**
     * Returns PHP's post_max_size in bytes, or 0 when PHP applies no such limit to this body, as under the CLI.
     *
     * @param string $method As the server gave it: PHP parses a POST only, case-sensitively.
     */
    public static function postMaxSize(string $method, ?string $contentType): int
    {
        if (PHP_SAPI === 'cli' || PHP_SAPI === 'phpdbg' || !self::phpParses($method, $contentType)) {
            return 0;
        }

        // Silenced: PHP already warned at startup about an invalid value.
        return max(0, @ini_parse_quantity((string) ini_get('post_max_size')));
    }

    /**
     * Whether the body ended early: a partial upload, or fewer bytes than its Content-Length.
     * With a Content-Encoding the length counts the encoded bytes, so it is not compared.
     *
     * @param string|null $raw Null when PHP parsed the body and kept none to compare.
     * @param array<string, FileUpload|array<int, FileUpload>> $files
     */
    public static function isIncomplete(HeaderBag $headers, ?string $raw, array $files): bool
    {
        if (self::hasPartialUpload($files)) {
            return true;
        }

        $declared = self::declared($headers->get('content-length'));

        return $raw !== null
            && $declared !== null
            && $headers->get('content-encoding', '') === ''
            && strlen($raw) < $declared;
    }

    /**
     * Whether PHP parses this body itself and leaves php://input empty: a multipart POST.
     *
     * @param string $method As the server gave it.
     */
    public static function phpConsumes(string $method, ?string $contentType): bool
    {
        return self::phpParses($method, $contentType) && self::mediaType($contentType) === 'multipart/form-data';
    }

    /** A Content-Length of digits only, surrounding whitespace ignored; null otherwise. */
    public static function declared(?string $contentLength): ?int
    {
        if ($contentLength === null) {
            return null;
        }

        $contentLength = trim($contentLength);

        return preg_match('/^\d+$/D', $contentLength) === 1 ? (int) $contentLength : null;
    }

    private static function phpParses(string $method, ?string $contentType): bool
    {
        return $method === 'POST'
            && self::iniFlag((string) ini_get('enable_post_data_reading'))
            && in_array(self::mediaType($contentType), ['application/x-www-form-urlencoded', 'multipart/form-data'], true);
    }

    /** PHP reads on, yes and true, in any case, and any non-zero number as true. */
    private static function iniFlag(string $value): bool
    {
        return in_array(strtolower($value), ['on', 'yes', 'true'], true) || (int) $value !== 0;
    }

    /** Cut where PHP cuts it to match its body parsers. */
    private static function mediaType(?string $contentType): string
    {
        $contentType ??= '';

        return strtolower(substr($contentType, 0, strcspn($contentType, ';, ')));
    }

    /** @param array<string, FileUpload|array<int, FileUpload>> $files */
    private static function hasPartialUpload(array $files): bool
    {
        foreach ($files as $entry) {
            foreach (is_array($entry) ? $entry : [$entry] as $file) {
                if ($file->errorCode === UPLOAD_ERR_PARTIAL) {
                    return true;
                }
            }
        }

        return false;
    }

    /** @param array<array-key, mixed> $fields */
    private static function fieldBytes(array $fields): int
    {
        $total = 0;

        foreach ($fields as $key => $value) {
            $total = self::add($total, strlen((string) $key));
            $total = self::add(
                $total,
                is_array($value) ? self::fieldBytes($value) : (is_scalar($value) ? strlen((string) $value) : 0),
            );
        }

        return $total;
    }

    /** @param array<string, FileUpload|array<int, FileUpload>> $files */
    private static function uploadedBytes(array $files): int
    {
        $total = 0;

        foreach ($files as $entry) {
            foreach (is_array($entry) ? $entry : [$entry] as $file) {
                $total = self::add($total, $file->sizeBytes);
            }
        }

        return $total;
    }

    private static function add(int $total, int $bytes): int
    {
        return $bytes > PHP_INT_MAX - $total ? PHP_INT_MAX : $total + $bytes;
    }
}
