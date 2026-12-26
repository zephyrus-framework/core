<?php

declare(strict_types=1);

namespace Zephyrus\Rendering;

/** Renders a page, named by a relative path without extension, to a string. */
interface RenderEngine
{
    /**
     * Renders the page with the given variables.
     *
     * @param array<string,mixed> $args
     * @throws RenderException If the page cannot be found or rendered.
     */
    public function render(string $page, array $args = []): string;

    /**
     * Check whether the given page template exists.
     */
    public function exists(string $page): bool;
}
