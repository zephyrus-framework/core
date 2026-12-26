<?php

declare(strict_types=1);

namespace Zephyrus\Http;

/** Immutable request body: the parsed fields and the raw content. */
final readonly class RequestBody
{
    /**
     * @param array<string, mixed> $data Parsed form or JSON fields.
     * @param ?int $readLimit The limit Request::fromGlobals() read the body with, 0 for none; null otherwise.
     */
    public function __construct(
        private array $data = [],
        private string $raw = '',
        private bool $malformed = false,
        private ?int $readLimit = null,
        private bool $truncated = false,
    ) {
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return $this->data[$key] ?? $default;
    }

    public function has(string $key): bool
    {
        return array_key_exists($key, $this->data);
    }

    /**
     * @return array<string, mixed>
     */
    public function all(): array
    {
        return $this->data;
    }

    public function isEmpty(): bool
    {
        return $this->data === [];
    }

    /**
     * Whether the body was malformed JSON, truncated or incomplete; its fields then read as empty.
     * Check it before validating.
     */
    public function isMalformed(): bool
    {
        return $this->malformed || $this->truncated;
    }

    /**
     * Whether the body went over the read limit of Request::fromGlobals(): no fields, but PHP's files stay listed.
     * Such a request is refused before any controller, with a 413 by default.
     */
    public function isTruncated(): bool
    {
        return $this->truncated;
    }

    /** Returns the limit Request::fromGlobals() read the body with: 0 for none, null for a body it did not build. */
    public function readLimit(): ?int
    {
        return $this->readLimit;
    }

    /** Returns the raw body as received, such as to verify a webhook signature. */
    public function raw(): string
    {
        return $this->raw;
    }
}
