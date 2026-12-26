<?php

declare(strict_types=1);

namespace Zephyrus\Rendering;

use Zephyrus\Core\Config\ConfigKeys;
use Zephyrus\Core\Config\ConfigSection;
use Zephyrus\Core\Config\ConfigurationException;

/** The `render:` configuration section. */
final class RenderConfig extends ConfigSection
{
    private const array SPELLINGS = [
        'engine' => ['engine'],
        'directory' => ['directory'],
        'cache' => ['cache'],
        'mode' => ['mode'],
        'extension' => ['extension'],
    ];

    public readonly string $engine;
    public readonly string $directory;
    public readonly string $cache;
    public readonly string $mode;
    public readonly string $extension;

    protected function sectionName(): string
    {
        return 'render';
    }

    /**
     * @param array<string, mixed> $values
     * @throws ConfigurationException when a key is unknown or a value has the wrong type.
     */
    public static function fromArray(array $values): static
    {
        ConfigKeys::read('render', $values, self::SPELLINGS);
        $instance = new static($values);
        $instance->engine = $instance->getString('engine', 'latte');
        $instance->directory = $instance->getString('directory', 'app/Views');
        $instance->cache = $instance->getString('cache', 'cache/latte');
        $instance->mode = $instance->getString('mode', 'always');
        $instance->extension = $instance->getString('extension', '.php');
        return $instance;
    }

    /**
     * Builds the engine this section names.
     *
     * @param string|null $basePath Resolves relative directory and cache paths; null leaves them as written.
     */
    public function createEngine(?string $basePath = null): RenderEngine
    {
        $directory = $this->resolvePath($this->directory, $basePath);
        $cache = $this->resolvePath($this->cache, $basePath);

        return match ($this->engine) {
            'latte' => new LatteEngine($directory, $cache, $this->mode),
            'php' => new PhpEngine($directory, $this->extension),
            default => throw RenderException::engineError(sprintf(
                'Unknown render engine [%s]. Supported engines: latte, php.',
                $this->engine,
            )),
        };
    }

    private function resolvePath(string $path, ?string $basePath): string
    {
        if (str_starts_with($path, '/')) {
            return $path;
        }

        if ($basePath === null) {
            return $path;
        }

        return rtrim($basePath, '/\\') . '/' . $path;
    }
}
