<?php

declare(strict_types=1);

namespace Zephyrus\Http;

/**
 * Streams Server-Sent Events from a generator, flushing after each one.
 * Close every output buffer first, with ob_end_clean(), or PHP holds the events back.
 */
final class SseEmitter
{
    /**
     * Streams every event $source yields.
     *
     * @param \Generator<mixed, SseEvent, mixed, mixed> $source
     */
    public function emit(\Generator $source): void
    {
        $this->sendHeaders();

        foreach ($source as $event) {
            echo $event->format();
            flush();
        }
    }

    private function sendHeaders(): void
    {
        if (headers_sent()) { // @codeCoverageIgnore
            return;           // @codeCoverageIgnore
        }

        header('Content-Type: text/event-stream');
        header('Cache-Control: no-cache');
        header('X-Accel-Buffering: no');
    }
}
