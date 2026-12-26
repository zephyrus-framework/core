<?php

declare(strict_types=1);

namespace Zephyrus\Rendering;

use Zephyrus\FileSystem\SafePath;

/**
 * Renders plain `.php` templates: `render('users/show')` includes `{directory}/users/show.php`.
 *
 * Nothing is escaped: pass every value written into HTML through e().
 * The page is untrusted: `..`, NUL bytes and files resolving outside the template directory are refused.
 */
final class PhpEngine implements RenderEngine
{
    private string $directory;
    private string $extension;

    /**
     * @param string $directory Absolute path to the template directory.
     * @param string $extension With its leading dot.
     */
    public function __construct(string $directory, string $extension = '.php')
    {
        $this->directory = rtrim($directory, '/\\');
        $this->extension = $extension;
    }

    public function render(string $page, array $args = []): string
    {
        $path = $this->resolvePath($page);

        if ($path === null) {
            throw RenderException::templateNotFound($page, $this->candidatePath($page));
        }

        try {
            return $this->capture($path, $args);
        } catch (\Throwable $e) {
            throw RenderException::renderFailed($page, $e);
        }
    }

    public function exists(string $page): bool
    {
        return $this->resolvePath($page) !== null;
    }

    private function resolvePath(string $page): ?string
    {
        $path = SafePath::within($this->directory, $page . $this->extension);

        return $path !== null && is_file($path) ? $path : null;
    }

    private function candidatePath(string $page): string
    {
        return $this->directory . '/' . ltrim($page, '/\\') . $this->extension;
    }

    /**
     * The static closure and the `$__path__`/`$__args__` names keep templates off `$this` and the locals safe.
     *
     * @param array<string,mixed> $__args__
     */
    private function capture(string $__path__, array $__args__): string
    {
        $renderer = static function (string $__path__, array $__args__): string {
            extract($__args__, EXTR_SKIP);
            ob_start();

            try {
                include $__path__;
                return (string) ob_get_clean();
            } catch (\Throwable $e) {
                ob_end_clean();
                throw $e;
            }
        };

        return $renderer($__path__, $__args__);
    }
}
