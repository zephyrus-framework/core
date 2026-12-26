<?php

declare(strict_types=1);

namespace Zephyrus\Core\Config;

use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Tag\TaggedValue;
use Symfony\Component\Yaml\Yaml;
use Zephyrus\Core\Cache\ConfigurationCache;
use Zephyrus\Exceptions\MessageValue;
use Zephyrus\FileSystem\SafePath;

/**
 * Parses a YAML configuration file, resolving `!env NAME[, default]` from $_ENV and the process environment.
 * Load .env files first. An unset variable without a default resolves to null.
 * The warmed cache beside the file is PHP that gets included: never read a YAML file from a directory
 * that someone else can write.
 */
final class ConfigurationFile
{
    /** Never add Yaml::PARSE_CONSTANT. */
    private const int YAML_FLAGS = Yaml::PARSE_CUSTOM_TAGS;

    /** @var array<string, mixed>|null */
    private ?array $content = null;

    public function __construct(
        private readonly string $path,
    ) {
    }

    /**
     * Returns the whole configuration, or one top-level section.
     *
     * @return mixed The full config array, a specific section, or null if the section does not exist.
     * @throws ConfigurationException when the file is missing, unparsable or not a mapping, or an !env tag is refused.
     */
    public function read(?string $section = null): mixed
    {
        $content = $this->parse();

        if ($section === null) {
            return $content;
        }

        return $content[$section] ?? null;
    }

    /**
     * Returns the parsed configuration as an array.
     *
     * @return array<string, mixed>
     * @throws ConfigurationException when the file is missing, unparsable or not a mapping, or an !env tag is refused.
     */
    public function toArray(): array
    {
        return $this->parse();
    }

    /**
     * Whether a top-level section exists.
     *
     * @throws ConfigurationException when the file is missing, unparsable or not a mapping, or an !env tag is refused.
     */
    public function hasSection(string $section): bool
    {
        return array_key_exists($section, $this->parse());
    }

    /**
     * Returns the top-level section names.
     *
     * @return string[]
     * @throws ConfigurationException when the file is missing, unparsable or not a mapping, or an !env tag is refused.
     */
    public function sections(): array
    {
        return array_keys($this->parse());
    }

    /**
     * Parses a YAML file with its tags unresolved. An empty file reads as empty; a non-mapping is refused.
     *
     * @internal Shared with ConfigurationCache, which caches this result.
     * @return array<string, mixed>
     * @throws ConfigurationException when the file cannot be read, does not parse or is not a mapping.
     */
    public static function parseYaml(string $path): array
    {
        if (!SafePath::isReadable($path)) {
            throw ConfigurationException::unreadable($path);
        }

        try {
            $parsed = Yaml::parseFile($path, self::YAML_FLAGS);
        } catch (ParseException $e) {
            throw ConfigurationException::parseFailed($path, $e->getParsedLine());
        } catch (\Throwable) {
            throw ConfigurationException::parseFailed($path, null);
        }

        if ($parsed === null) {
            return [];
        }
        if (!is_array($parsed) || ($parsed !== [] && array_is_list($parsed))) {
            throw ConfigurationException::invalidFormat($path, 'must be a mapping of sections');
        }

        return $parsed;
    }

    /** @return array<string, mixed> */
    private function parse(): array
    {
        if ($this->content !== null) {
            return $this->content;
        }

        if (SafePath::isStreamWrapperUrl($this->path)) {
            throw ConfigurationException::streamWrapperUrl($this->path);
        }

        if (!SafePath::isFile($this->path)) {
            throw ConfigurationException::fileNotFound($this->path);
        }

        $parsed = ConfigurationCache::forSource($this->path)->load() ?? self::parseYaml($this->path);
        $this->content = $this->processYamlTags($parsed);

        return $this->content;
    }

    /**
     * @param array<string, mixed> $config
     * @param string|null $prefix Dotted path of $config, used to name the key in error messages.
     * @return array<string, mixed>
     */
    private function processYamlTags(#[\SensitiveParameter] array $config, ?string $prefix = null): array
    {
        foreach ($config as $key => $value) {
            $path = $prefix === null ? (string) $key : $prefix . '.' . $key;

            if ($prefix === null && $key === RouterConfig::SECTION) {
                RouterConfig::refuseTags($value);
            }

            if (is_array($value)) {
                $config[$key] = $this->processYamlTags($value, $path);
            } elseif ($value instanceof TaggedValue) {
                $config[$key] = $this->resolveTag($value, $path);
            }
        }

        return $config;
    }

    private function resolveTag(#[\SensitiveParameter] TaggedValue $tagged, string $path): mixed
    {
        return match ($tagged->getTag()) {
            'env' => $this->resolveEnvTag($tagged->getValue(), $path),
            default => $tagged->getValue(),
        };
    }

    private function resolveEnvTag(#[\SensitiveParameter] mixed $value, string $path): mixed
    {
        if (is_array($value)) {
            throw new ConfigurationException(
                sprintf(
                    '!env tag at %s: it must name one variable, not a list or mapping.',
                    MessageValue::quote($path),
                ),
            );
        }

        $raw = (string) $value;
        $arguments = explode(',', $raw, 2);
        $envKey = trim($arguments[0], " \t\n\r\0\x0B\"'");
        $default = isset($arguments[1]) ? trim($arguments[1], " \t\n\r\0\x0B\"'") : null;

        if ($envKey === '') {
            throw new ConfigurationException(
                sprintf('!env tag at %s: it has an empty variable name.', MessageValue::quote($path)),
            );
        }

        $refusal = EnvironmentVariable::refusalReason($envKey);
        if ($refusal !== null) {
            throw new ConfigurationException(
                sprintf('!env tag at %s: the variable name is refused: %s', MessageValue::quote($path), $refusal),
            );
        }

        return EnvironmentVariable::read($envKey) ?? $default;
    }
}
