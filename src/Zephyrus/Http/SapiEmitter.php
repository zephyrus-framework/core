<?php

declare(strict_types=1);

namespace Zephyrus\Http;

/**
 * Emits a Response to the PHP SAPI: status line, headers, then the body in chunks.
 * Skips the headers when some have already been sent, and still writes the body.
 * Adds each Set-Cookie line to those PHP queued, so the session cookie survives; other headers replace the queued one.
 */
final class SapiEmitter implements EmitterInterface
{
    private const int DEFAULT_CHUNK_SIZE = 8192;

    private const string SET_COOKIE_PREFIX = 'set-cookie:';

    /**
     * @throws \InvalidArgumentException When $chunkSize is not positive.
     */
    public function __construct(
        private readonly int $chunkSize = self::DEFAULT_CHUNK_SIZE,
    ) {
        if ($chunkSize < 1) {
            throw new \InvalidArgumentException(sprintf('The chunk size must be positive, %d given.', $chunkSize));
        }
    }

    public function emit(Response $response): void
    {
        $this->emitHeaders($response);
        $this->emitBody($response->body);
    }

    private function emitHeaders(Response $response): void
    {
        if (headers_sent()) { // @codeCoverageIgnore
            return;           // @codeCoverageIgnore
        }

        header($response->toStatusLine(), true, $response->status);

        foreach ($response->toHeaderLines() as $line) {
            header($line, !self::isSetCookie($line));
        }
    }

    private static function isSetCookie(string $line): bool
    {
        return stripos($line, self::SET_COOKIE_PREFIX) === 0;
    }

    private function emitBody(string $body): void
    {
        if ($body === '') {
            return;
        }

        $length = strlen($body);
        $offset = 0;

        while ($offset < $length) {
            echo substr($body, $offset, $this->chunkSize);
            $offset += $this->chunkSize;
        }
    }
}
