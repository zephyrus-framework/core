<?php

declare(strict_types=1);

namespace Zephyrus\Rendering;

use Zephyrus\Exceptions\MessageValue;
use Zephyrus\Exceptions\ZephyrusRuntimeException;

/** Thrown when rendering fails: missing template, engine misconfiguration or render-time error. */
final class RenderException extends ZephyrusRuntimeException
{
    private ?string $resolvedPath = null;

    /** A missing template; the message names the page only, never the server path. */
    public static function templateNotFound(string $page, string $resolvedPath): self
    {
        $exception = new self(sprintf('Template [%s] not found.', $page));
        $exception->resolvedPath = $resolvedPath;

        return $exception;
    }

    /**
     * A template name asked for a namespace that was never declared.
     *
     * @param list<string> $declared
     */
    public static function unknownTemplateNamespace(string $namespace, array $declared): self
    {
        return new self(sprintf(
            'Template namespace %s is not declared (call LatteEngine::addNamespace() first). Declared namespaces: %s.',
            MessageValue::quote($namespace),
            $declared === [] ? 'none' : implode(', ', array_map(MessageValue::quote(...), $declared)),
        ));
    }

    /** The server path tried for a missing template, or null for other failures. */
    public function resolvedPath(): ?string
    {
        return $this->resolvedPath;
    }

    /** A failed render; the previous message is appended verbatim and may name a server path. */
    public static function renderFailed(string $page, \Throwable $previous): self
    {
        return new self(
            sprintf('Failed to render template [%s]: %s', $page, $previous->getMessage()),
            previous: $previous,
        );
    }

    /**
     * The rendering engine is misconfigured.
     */
    public static function engineError(string $message, ?\Throwable $previous = null): self
    {
        return new self($message, previous: $previous);
    }
}
