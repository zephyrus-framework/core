<?php

declare(strict_types=1);

namespace Zephyrus\Formatting;

/**
 * Checks shared by Formatter and LocalizationConfig, so both refuse the same values with the same reason.
 *
 * @internal
 */
final class FormatterInput
{
    /** A whole sentence, appended after a refusal. */
    public const string DATE_PATTERN_RULE = 'Use short, medium, long, full or an ICU pattern';

    public const string CURRENCY_CODE_RULE = 'must be three ASCII letters, for example CAD';

    private const string SEPARATOR_RULE = "must be one of , . ' U+2019, a space, U+00A0, U+202F or U+2009, "
        . 'or empty to turn grouping off';

    private const array GROUPING_SEPARATORS = [',', '.', "'", "\u{2019}", ' ', "\u{00A0}", "\u{202F}", "\u{2009}"];

    /**
     * Returns why the grouping separator is refused, or null when it is accepted. Callers handle '' before asking.
     */
    public static function groupingSeparatorRefusal(string $separator): ?string
    {
        return in_array($separator, self::GROUPING_SEPARATORS, true) ? null : self::SEPARATOR_RULE;
    }

    /**
     * Returns why a default date, time or datetime pattern is refused, or null when it is accepted.
     */
    public static function datePatternRefusal(string $pattern): ?string
    {
        return match (strtolower(trim($pattern))) {
            'none' => 'it formats nothing',
            '' => 'it is empty',
            default => null,
        };
    }

    /**
     * Tells whether the code is three ASCII letters (the shape of an ISO 4217 code).
     */
    public static function isCurrencyCode(string $code): bool
    {
        return preg_match('/^[A-Za-z]{3}$/D', $code) === 1;
    }
}
