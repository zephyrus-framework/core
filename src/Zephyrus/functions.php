<?php

declare(strict_types=1);

/**
 * Zephyrus global helper functions, autoloaded via composer.json autoload.files.
 */

use Zephyrus\Core\App;
use Zephyrus\Core\Config\Configuration;
use Zephyrus\Core\Config\EnvironmentVariable;
use Zephyrus\Formatting\FormatterException;

if (!function_exists('env')) {
    /**
     * Reads an environment variable from $_ENV or the process environment, or $default when unset.
     * $_SERVER is never consulted (client-controlled); true, false, null and empty, parenthesised or not, are cast.
     *
     * @throws \InvalidArgumentException for a refused variable name, see {@see \Zephyrus\Core\Config\EnvironmentVariable::read()}.
     */
    function env(string $key, mixed $default = null): mixed
    {
        $value = EnvironmentVariable::read($key);

        if ($value === null) {
            return $default;
        }

        return match (strtolower($value)) {
            'true', '(true)'   => true,
            'false', '(false)' => false,
            'null', '(null)'   => null,
            'empty', '(empty)' => '',
            default            => $value,
        };
    }
}

if (!function_exists('config')) {
    /**
     * Reads a config section, or a dot-notation property of it; $default when there is no configuration, the custom
     * section is unknown or the property is missing.
     *
     * @return mixed The ConfigSection (or built-in config object) when $property is null, else the property value.
     * @throws \InvalidArgumentException when $section is a spelling of a built-in section (see Configuration::section()).
     */
    function config(string $section, ?string $property = null, mixed $default = null): mixed
    {
        $configuration = App::getConfiguration();
        if ($configuration === null) {
            return $default;
        }

        $configSection = in_array($section, Configuration::BUILT_IN_SECTIONS, true)
            ? $configuration->{$section}
            : $configuration->section($section);
        if ($configSection === null) {
            return $default;
        }

        if ($property === null) {
            return $configSection;
        }

        if ($configSection instanceof \Zephyrus\Core\Config\ConfigSection) {
            return $configSection->get($property, $default);
        }

        if (property_exists($configSection, $property)) {
            return $configSection->$property;
        }

        return $default;
    }
}

if (!function_exists('session')) {
    /**
     * Reads a session value, or sets several from an array (returns null); without a manager, $default and no writes.
     *
     * @param string|array<string, mixed> $key Session key, or key-value pairs to set.
     * @throws \Zephyrus\Session\SessionException when a manager is registered and writing finds no active session.
     */
    function session(string|array $key, mixed $default = null): mixed
    {
        $manager = App::getSession();
        if ($manager === null) {
            return is_string($key) ? $default : null;
        }

        if (is_array($key)) {
            foreach ($key as $k => $v) {
                $manager->set($k, $v);
            }
            return null;
        }

        return $manager->get($key, $default);
    }
}

if (!function_exists('localize')) {
    /**
     * Translate a key with {placeholder} interpolation. Without a translator, returns $key unchanged.
     *
     * @param string               $key        The translation key (e.g. 'messages.welcome').
     * @param array<string, mixed> $parameters Named parameters for {placeholder} interpolation.
     * @param string|null          $locale     Optional locale override.
     */
    function localize(string $key, array $parameters = [], ?string $locale = null): string
    {
        $translator = App::getTranslator();
        if ($translator === null) {
            return $key;
        }
        return $translator->trans($key, $parameters, $locale);
    }
}

if (!function_exists('i18n')) {
    /**
     * Alias for localize().
     */
    function i18n(string $key, array $parameters = [], ?string $locale = null): string
    {
        return localize($key, $parameters, $locale);
    }
}

if (!function_exists('e')) {
    /**
     * Escapes a value for HTML output, single quotes included; null renders as an empty string.
     * The php engine does not escape: pass every variable it prints through e(). Invalid UTF-8 becomes U+FFFD, not ''.
     *
     * @param string|int|float|bool|Stringable|null $value
     */
    function e(string|int|float|bool|Stringable|null $value): string
    {
        return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}

if (!function_exists('format')) {
    /**
     * Formats a value with the Formatter service; built-in names are in Formatter::BUILT_IN_FORMATTERS.
     *
     * @throws FormatterException when no Formatter is set, or when $type is
     *         neither a registered custom formatter nor a built-in formatter.
     */
    function format(string $type, mixed ...$args): string
    {
        $formatter = App::getFormatter();
        if ($formatter === null) {
            throw FormatterException::formatterRequired($type);
        }

        return $formatter->format($type, ...$args);
    }
}

if (!function_exists('asset')) {
    /**
     * Generates a cache-busted asset URL; without an asset manager, returns $path unchanged.
     *
     * @param string $path The asset path relative to the public directory.
     */
    function asset(string $path): string
    {
        $assetManager = App::getAsset();
        if ($assetManager === null) {
            return $path;
        }
        return $assetManager->url($path);
    }
}

if (!function_exists('route')) {
    /**
     * Generates the URL of a named route.
     *
     * @param array<string, scalar>               $parameters Path parameters, keyed by placeholder name.
     * @param array<string, scalar|array<scalar>> $query      Query string values.
     * @param string|null                         $fragment   The URL fragment, with or without its leading "#".
     * @throws \LogicException when no URL generator is installed.
     * @throws \Zephyrus\Routing\Exception\RouteUrlGenerationException for an unknown name, a missing or unexpected
     *         parameter, or a value violating its constraint.
     */
    function route(string $name, array $parameters = [], array $query = [], ?string $fragment = null): string
    {
        $generator = App::getUrlGenerator();
        if ($generator === null) {
            throw new \LogicException('route() needs the application routes: build the application with ApplicationBuilder::withRouter(), or call App::setUrlGenerator().');
        }

        return $generator->generate($name, $parameters, $query, $fragment);
    }
}

if (!function_exists('embed')) {
    /**
     * Returns an asset's file contents (e.g. SVG) as is; without an asset manager, ''.
     *
     * @param string $path The asset path relative to the public directory.
     */
    function embed(string $path): string
    {
        $assetManager = App::getAsset();
        if ($assetManager === null) {
            return '';
        }
        return $assetManager->embed($path);
    }
}

if (!function_exists('nonce')) {
    /**
     * Return the CSP nonce of the current request, shared by all script and style tags.
     */
    function nonce(): string
    {
        return App::nonce();
    }
}
