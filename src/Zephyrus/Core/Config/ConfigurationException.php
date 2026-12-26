<?php

declare(strict_types=1);

namespace Zephyrus\Core\Config;

use Zephyrus\Exceptions\MessageValue;
use Zephyrus\Exceptions\ZephyrusException;
use Zephyrus\FileSystem\SafePath;

/**
 * Thrown when configuration loading, parsing or validation fails.
 * Messages carry a file's basename, never its absolute path (see path()) nor a parser message, which can quote a value.
 */
final class ConfigurationException extends ZephyrusException
{
    private const string PLAIN_FIELD_PATTERN = '/\A[A-Za-z0-9._\-\[\]]{1,64}\z/';

    private const string INVALID_VALUE_FORMAT = "Configuration section '%s' field %s has invalid value %s: %s.";

    private const string VALUE_PLACEHOLDER = '[value]';

    private ?string $path = null;

    private ?string $section = null;

    private ?string $field = null;

    private ?string $reason = null;

    private ?string $messageWithoutValue = null;

    public static function missingRequired(string $section, string $field): self
    {
        $exception = new self(sprintf(
            "Configuration section '%s' requires field %s but none was provided.",
            $section,
            self::shownField($field),
        ));
        $exception->section = $section;
        $exception->field = $field;

        return $exception;
    }

    /** A field the framework no longer reads. The explanation goes into the message unescaped. */
    public static function removedField(string $section, string $field, string $explanation): self
    {
        $exception = new self(sprintf(
            "Configuration section '%s' field %s has been REMOVED from Zephyrus and is no longer honoured. %s",
            $section,
            self::shownField($field),
            $explanation,
        ));
        $exception->section = $section;
        $exception->field = $field;

        return $exception;
    }

    /**
     * A key the section does not read, with the closest spelling or the accepted keys. Its value is not shown.
     *
     * @param list<string> $acceptedKeys
     */
    public static function unknownKey(string $section, string $field, ?string $suggestion, array $acceptedKeys): self
    {
        $exception = new self(sprintf(
            "Configuration section '%s' field %s is an unknown key: %s",
            $section,
            self::shownField($field),
            $suggestion === null
                ? 'the accepted keys are ' . implode(', ', $acceptedKeys) . '.'
                : 'did you mean ' . MessageValue::quote($suggestion) . '?',
        ));
        $exception->section = $section;
        $exception->field = $field;

        return $exception;
    }

    /** A dotted key written flat where its first part is a mapping of the section. */
    public static function flatKey(string $section, string $field, string $mapping, ?string $exampleKey = null): self
    {
        $example = $exampleKey !== null && preg_match(self::PLAIN_FIELD_PATTERN, $exampleKey) === 1
            ? sprintf(', such as %s: { %s: ... }', $mapping, $exampleKey)
            : '';
        $exception = new self(sprintf(
            "Configuration section '%s' field %s is written flat: nest it under %s%s.",
            $section,
            self::shownField($field),
            self::shownField($mapping),
            $example,
        ));
        $exception->section = $section;
        $exception->field = $field;

        return $exception;
    }

    /** A top-level key that misspells a section. */
    public static function unknownSection(string $section, string $suggestion, string $advice = ''): self
    {
        $exception = new self(sprintf(
            'Configuration key %s is not a known section: did you mean %s?%s',
            self::shownField($section),
            MessageValue::quote($suggestion),
            $advice === '' ? '' : ' ' . $advice,
        ));
        $exception->section = $section;

        return $exception;
    }

    /** A value of the wrong type, refused without showing it. $requirement reads like 'must be a mapping'. */
    public static function invalidType(string $section, string $field, string $requirement): self
    {
        $exception = new self(sprintf(
            "Configuration section '%s' field %s %s.",
            $section,
            self::shownField($field),
            $requirement,
        ));
        $exception->section = $section;
        $exception->field = $field;
        $exception->reason = $requirement;

        return $exception;
    }

    /** Two spellings of one setting in the same section; field() is the first. */
    public static function conflictingKeys(string $section, string $first, string $second): self
    {
        $exception = new self(sprintf(
            "Configuration section '%s' sets both %s and %s: keep one.",
            $section,
            self::shownField($first),
            self::shownField($second),
        ));
        $exception->section = $section;
        $exception->field = $first;

        return $exception;
    }

    /**
     * A refused value, shown in the message: never pass a secret; invalidType() refuses without showing the value.
     * A caller's trace frame still holds the value unless that parameter is #[\SensitiveParameter].
     */
    public static function invalidValue(
        string $section,
        string $field,
        #[\SensitiveParameter] mixed $value,
        string $reason,
    ): self {
        return self::refusedValue($section, $field, MessageValue::describe($value), $reason);
    }

    /**
     * invalidValue() for a secret: the value is never received.
     *
     * @internal
     */
    public static function invalidSecretValue(string $section, string $field, string $reason): self
    {
        return self::refusedValue($section, $field, self::VALUE_PLACEHOLDER, $reason);
    }

    private static function refusedValue(string $section, string $field, #[\SensitiveParameter] string $shownValue, string $reason): self
    {
        $shownField = self::shownField($field);
        $exception = new self(sprintf(self::INVALID_VALUE_FORMAT, $section, $shownField, $shownValue, $reason));
        $exception->section = $section;
        $exception->field = $field;
        $exception->reason = $reason;
        $exception->messageWithoutValue = sprintf(
            self::INVALID_VALUE_FORMAT,
            $section,
            $shownField,
            self::VALUE_PLACEHOLDER,
            $reason,
        );

        return $exception;
    }

    /** The section key, or the class name of the ConfigSection whose getter refused a value. Null for other refusals. */
    public function section(): ?string
    {
        return $this->section;
    }

    /** The field the refusal names, as passed, or null. */
    public function field(): ?string
    {
        return $this->field;
    }

    /** The reason of invalidValue() or the requirement of invalidType(), or null. */
    public function reason(): ?string
    {
        return $this->reason;
    }

    /** The invalidValue() message with the value replaced by [value], or null for any other refusal. */
    public function messageWithoutValue(): ?string
    {
        return $this->messageWithoutValue;
    }

    public static function fileNotFound(string $path): self
    {
        return self::withPath(sprintf('Configuration file not found: %s', basename($path)), $path);
    }

    public static function loadFailed(string $path, ?\Throwable $previous = null): self
    {
        return self::withPath(
            sprintf('Configuration file failed to load: %s', basename($path)),
            $path,
            $previous,
        );
    }

    public static function unreadable(string $path): self
    {
        return self::withPath(sprintf('Configuration file is not readable: %s', basename($path)), $path);
    }

    /** A YAML syntax error. It takes no parser exception, whose message and trace can quote a secret. */
    public static function parseFailed(string $path, ?int $line = null): self
    {
        return self::withPath(sprintf(
            "Failed to parse configuration file [%s]: invalid YAML%s (the parser's detail is withheld, since it can quote a secret from the file).",
            basename($path),
            $line !== null && $line >= 1 ? ' near line ' . $line : '',
        ), $path);
    }

    public static function invalidFormat(string $path, string $reason = 'must return an array'): self
    {
        return self::withPath(sprintf('Configuration file %s: %s', basename($path), $reason), $path);
    }

    /** A configuration file given as a stream wrapper URL; only the scheme is named. */
    public static function streamWrapperUrl(string $path): self
    {
        return new self(sprintf(
            'Configuration file must be a local path, not a stream wrapper URL (%s)',
            SafePath::streamWrapperScheme($path) ?? 'stream wrapper',
        ));
    }

    /** The path this exception is about, as the factory received it, or null. */
    public function path(): ?string
    {
        return $this->path;
    }

    private static function shownField(string $field): string
    {
        return preg_match(self::PLAIN_FIELD_PATTERN, $field) === 1 ? "'" . $field . "'" : MessageValue::quote($field);
    }

    private static function withPath(string $message, string $path, ?\Throwable $previous = null): self
    {
        $exception = new self($message, previous: $previous);
        $exception->path = $path;

        return $exception;
    }

    public static function invalidPath(string $reason): self
    {
        return new self($reason);
    }

    /**
     * A `security:` setting that the global middlewares do not enforce as declared, refused at boot.
     * The framework adds no middleware from configuration, which would duplicate those an application mounts.
     *
     * @param array<string, string> $unwired setting name => instruction for enforcing it
     */
    public static function unwiredSecurity(array $unwired): self
    {
        $lines = [];
        foreach ($unwired as $setting => $instruction) {
            $lines[] = sprintf('  - %s is not enforced as declared: %s', $setting, $instruction);
        }

        return new self(
            "Configuration declares security settings that this application does not enforce as declared:\n"
            . implode("\n", $lines)
            . "\n\nApply the fix given for each setting, or acknowledge the gap explicitly with "
            . 'ApplicationBuilder::withAcknowledgedSecurityKeys([...]) when the protection is provided '
            . 'elsewhere (a reverse proxy, a wrapping middleware, the web server).',
        );
    }

    /** A form POST truncated by a post_max_size below security.maxBodySize. */
    public static function postMaxSizeBelowConfiguredLimit(int $postMaxSize, int $configuredLimit): self
    {
        if ($configuredLimit === 0) {
            return new self(sprintf(
                "PHP's post_max_size (%d bytes) bounds a form POST, but security.maxBodySize is 0 (unlimited): PHP drops "
                    . 'or cuts the fields and files of a form POST past it before the application runs. Set '
                    . 'security.maxBodySize to the largest body the application accepts and post_max_size to at least that.',
                $postMaxSize,
            ));
        }

        return new self(sprintf(
            "PHP's post_max_size (%d bytes) is below security.maxBodySize (%d): PHP drops or cuts the fields and files "
                . 'of a form POST past it before the application runs. Raise post_max_size to at least security.maxBodySize.',
            $postMaxSize,
            $configuredLimit,
        ));
    }

    /** A body truncated by a read limit below security.maxBodySize. */
    public static function bodyReadBelowConfiguredLimit(int $readLimit, int $configuredLimit): self
    {
        if ($configuredLimit === 0) {
            return new self(sprintf(
                'Request::fromGlobals() read the body with a limit of %d bytes, but security.maxBodySize is 0 '
                    . '(unlimited): set security.maxBodySize to the largest body the application accepts and pass '
                    . 'maxBodySize: $config->security->maxBodySize to Request::fromGlobals(); a limit of 0 reads any '
                    . 'body whole into memory.',
                $readLimit,
            ));
        }

        return new self(sprintf(
            'Request::fromGlobals() read the body with a limit of %d bytes, but security.maxBodySize allows %d: '
                . 'pass maxBodySize: $config->security->maxBodySize to Request::fromGlobals().',
            $readLimit,
            $configuredLimit,
        ));
    }

    /** ContentSecurityPolicyMiddleware registered before a SecureHeadersMiddleware that sets its own csp. */
    public static function shadowedContentSecurityPolicy(): self
    {
        return new self(
            'ContentSecurityPolicyMiddleware is registered before SecureHeadersMiddleware, whose csp is set, '
            . 'so the policy registered first is never sent. Register ContentSecurityPolicyMiddleware after '
            . 'SecureHeadersMiddleware, or leave SecureHeadersConfig::csp empty.',
        );
    }
}
