<?php

declare(strict_types=1);

namespace Zephyrus\Rendering;

use Zephyrus\Http\Response;

/** Adds render(), renderWith() and html() to a controller. */
trait RenderResponses
{
    private ?RenderEngine $renderEngine = null;

    public function setRenderEngine(RenderEngine $engine): void
    {
        $this->renderEngine = $engine;
    }

    /**
     * Renders a template with the configured engine as an HTML response.
     *
     * @param array<string,mixed> $args
     */
    protected function render(string $page, array $args = [], int $status = 200): Response
    {
        return Response::html(
            $this->getRenderEngine()->render($page, $args),
            $status,
        );
    }

    /**
     * Renders a template with the given engine as an HTML response.
     *
     * @param array<string,mixed> $args
     */
    protected function renderWith(RenderEngine $engine, string $page, array $args = [], int $status = 200): Response
    {
        return Response::html(
            $engine->render($page, $args),
            $status,
        );
    }

    /** Returns the string as an HTML response, unescaped. */
    protected function html(string $content, int $status = 200): Response
    {
        return Response::html($content, $status);
    }

    private function getRenderEngine(): RenderEngine
    {
        if ($this->renderEngine === null) {
            throw RenderException::engineError(
                'No render engine has been configured. Call withRenderEngine() on the builder, '
                . 'or setRenderEngine() from your own controller factory.',
            );
        }

        return $this->renderEngine;
    }
}
