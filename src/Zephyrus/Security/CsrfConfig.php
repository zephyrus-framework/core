<?php

declare(strict_types=1);

namespace Zephyrus\Security;

use InvalidArgumentException;
use Zephyrus\Core\Config\ConfigKeys;
use Zephyrus\Core\Config\ConfigurationException;
use Zephyrus\Core\Config\SecurityConfig;
use Zephyrus\Exceptions\MessageValue;
use Zephyrus\Exceptions\RegexCompilation;

use function is_array;
use function is_string;
use function preg_match;
use function preg_replace;
use function sprintf;
use function str_ends_with;
use function str_starts_with;
use function strlen;
use function strrpos;
use function substr;
use function trim;

/**
 * Immutable configuration for CsrfMiddleware.
 * An excluded path loses its CSRF protection, so its route must authenticate the caller another way.
 * A pattern must be anchored: "#^/webhooks/#" for all paths under a route, "#^/webhooks$#D" for the route itself.
 * Without the D modifier, "$" also matches before a final newline.
 */
final class CsrfConfig
{
    /** Refusal message for injectToken, without its final period; %s is the body field name. */
    public const string INJECTION_REFUSAL = 'Automatic token injection is not supported because it cannot follow '
        . 'the browser\'s HTML parsing and could send the token to another site. Add a hidden "%s" field to your '
        . 'form templates, filled with the escaped value of CsrfTokenManagerInterface::getToken()';

    private const string EXAMPLE_PATTERN = '#^/webhooks/#';

    private const array SPELLINGS = [
        'enabled' => ['enabled', 'csrf_enabled', 'csrfEnabled'],
        'bodyField' => ['bodyField', 'body_field'],
        'headerName' => ['headerName', 'header_name'],
        'injectToken' => ['injectToken', 'inject_token', 'csrf_auto_html', 'csrfAutoHtml'],
        'excludedPathPatterns' => [
            'excludedPathPatterns', 'excluded_path_patterns', 'csrf_exceptions', 'csrfExceptions',
        ],
    ];

    /** @var list<string> */
    public readonly array $excludedPathPatterns;

    /**
     * @param array<mixed> $excludedPathPatterns Anchored PCRE patterns, matched against the request path.
     * @throws InvalidArgumentException when $injectToken is true or an exclusion pattern is refused.
     */
    public function __construct(
        public readonly string $bodyField            = '_csrf_token',
        public readonly string $headerName           = 'X-CSRF-Token',
        /** @deprecated since 0.14, will be removed in 4.0. Leave it unset: true is refused. */
        public readonly bool   $injectToken          = false,
        array                  $excludedPathPatterns = [],
        public readonly bool   $enabled              = true,
    ) {
        if ($injectToken) {
            throw new InvalidArgumentException(
                sprintf(self::INJECTION_REFUSAL, MessageValue::escapeControls($bodyField)) . '.',
            );
        }

        $this->excludedPathPatterns = self::normalizeExcludedPathPatterns($excludedPathPatterns);
    }

    /** Returns a config with all defaults (no exclusions). */
    public static function defaults(): self
    {
        return new self();
    }

    /**
     * Builds the configuration from the application's security section.
     *
     * @throws InvalidArgumentException when an exclusion pattern is refused.
     */
    public static function fromSecurityConfig(SecurityConfig $security): self
    {
        return new self(
            enabled: $security->csrfEnabled,
            excludedPathPatterns: self::normalizeExcludedPathPatterns($security->csrfExceptions, 'security.csrf.exceptions[%s]'),
        );
    }

    /**
     * Builds the configuration from an array keyed in camelCase or snake_case, refusing an unknown key.
     *
     * @param array<string, mixed> $config
     * @throws InvalidArgumentException when injectToken is true or an exclusion list or pattern is refused.
     * @throws ConfigurationException when a key is unknown or repeated, or a flag does not read as a boolean.
     */
    public static function fromArray(array $config): self
    {
        $keys = ConfigKeys::read('csrf', $config, self::SPELLINGS, unlisted: ['injectToken']);

        return new self(
            enabled: $keys->boolean('enabled', true),
            bodyField: (string) ($keys->value('bodyField') ?? '_csrf_token'),
            headerName: (string) ($keys->value('headerName') ?? 'X-CSRF-Token'),
            injectToken: $keys->boolean('injectToken', false),
            excludedPathPatterns: self::normalizeExcludedPathPatterns($keys->value('excludedPathPatterns') ?? []),
        );
    }

    /** @return list<string> */
    private static function normalizeExcludedPathPatterns(mixed $patterns, string $label = 'CSRF excluded path pattern at index %s'): array
    {
        if (!is_array($patterns)) {
            throw new InvalidArgumentException('CSRF excluded path patterns must be an array of regex strings.');
        }

        $normalized = [];
        foreach ($patterns as $index => $pattern) {
            $where = sprintf($label, MessageValue::escapeControls((string) $index));

            if (!is_string($pattern) || trim($pattern) === '') {
                throw new InvalidArgumentException(sprintf('%s must be a non-empty string such as %s.', $where, self::EXAMPLE_PATTERN));
            }

            $compilationError = RegexCompilation::error($pattern);
            if ($compilationError !== null) {
                throw new InvalidArgumentException(sprintf(
                    '%s is not a valid regex: %s (%s; expected a shape such as %s).',
                    $where,
                    MessageValue::escapeControls($pattern),
                    MessageValue::escapeControls($compilationError),
                    self::EXAMPLE_PATTERN,
                ));
            }

            self::assertPatternIsAnchored($pattern, $where);

            $normalized[] = $pattern;
        }

        return $normalized;
    }

    /** Syntactic on purpose: a shape a reader can verify beats an analysis that could be quietly wrong. */
    private static function assertPatternIsAnchored(string $pattern, string $where): void
    {
        $body = self::patternBody($pattern);

        if ($body === null) {
            throw new InvalidArgumentException(sprintf(
                '%s is not a delimited regex: %s (expected a shape such as %s).',
                $where,
                MessageValue::escapeControls($pattern),
                self::EXAMPLE_PATTERN,
            ));
        }

        $anchorable = preg_replace('/^\(\?[a-zA-Z]+\)/', '', $body) ?? $body;

        if (!str_starts_with($anchorable, '^') && !str_starts_with($anchorable, '\A')) {
            throw new InvalidArgumentException(sprintf(
                '%s must start with "^" so it cannot match in the middle of a path: %s (expected a shape such as %s).',
                $where,
                MessageValue::escapeControls($pattern),
                self::EXAMPLE_PATTERN,
            ));
        }

        $endsAtBoundary = str_ends_with($body, '/')
            || str_ends_with($body, '$')
            || str_ends_with($body, '\z')
            || str_ends_with($body, '\Z');

        if (!$endsAtBoundary) {
            throw new InvalidArgumentException(sprintf(
                '%s must end with "/" (the route and everything under it) or "$" (that exact path), otherwise '
                . 'it also exempts every sibling route sharing the prefix: %s (expected a shape such as %s).',
                $where,
                MessageValue::escapeControls($pattern),
                self::EXAMPLE_PATTERN,
            ));
        }
    }

    private static function patternBody(string $pattern): ?string
    {
        if (strlen($pattern) < 2) {
            return null;
        }

        $opening = $pattern[0];
        $closing = match ($opening) {
            '(' => ')',
            '[' => ']',
            '{' => '}',
            '<' => '>',
            default => $opening,
        };

        $end = strrpos($pattern, $closing);

        if ($end === false || $end < 1) {
            return null;
        }

        return substr($pattern, 1, $end - 1);
    }
}
