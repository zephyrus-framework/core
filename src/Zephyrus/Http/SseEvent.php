<?php

declare(strict_types=1);

namespace Zephyrus\Http;

/** One Server-Sent Event in the text/event-stream format. */
final readonly class SseEvent
{
    /**
     * @param int|null $retry Reconnection delay in milliseconds.
     *
     * @throws \InvalidArgumentException When $event or $id contains a line break or a NUL byte.
     */
    public function __construct(
        public string $data,
        public ?string $event = null,
        public ?string $id = null,
        public ?int $retry = null,
    ) {
        // Raw line breaks in event or id would forge extra fields on the wire.
        self::assertSingleLine($event, 'event');
        self::assertSingleLine($id, 'id');
    }

    private static function assertSingleLine(?string $value, string $field): void
    {
        if ($value === null) {
            return;
        }

        if (strpbrk($value, "\n\r\0") !== false) {
            throw new \InvalidArgumentException(sprintf(
                'SSE field "%s" must not contain a newline, a carriage return or a NUL byte.',
                $field,
            ));
        }
    }

    /**
     * Serialises the event, each line break in $data starting a new "data:" line.
     *
     * @return non-empty-string
     */
    public function format(): string
    {
        $lines = [];

        if ($this->retry !== null) {
            $lines[] = "retry: {$this->retry}";
        }

        if ($this->id !== null) {
            $lines[] = "id: {$this->id}";
        }

        if ($this->event !== null) {
            $lines[] = "event: {$this->event}";
        }

        // A lone CR also ends a line in event-stream, so it is normalised to LF.
        $data = str_replace(["\r\n", "\r"], "\n", $this->data);

        foreach (explode("\n", $data) as $line) {
            $lines[] = "data: {$line}";
        }

        return implode("\n", $lines) . "\n\n";
    }
}
