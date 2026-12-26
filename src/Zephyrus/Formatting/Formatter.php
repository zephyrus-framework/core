<?php

declare(strict_types=1);

namespace Zephyrus\Formatting;

use DateTimeInterface;
use IntlDateFormatter;
use Locale;
use NumberFormatter;

/** Formats numbers, money, dates, durations, sizes and lists for a locale, on top of ext-intl. */
final class Formatter
{
    private string $locale;
    private bool $french;
    private string $plainNumberLocale;
    private ?string $defaultCurrency;
    private string $defaultDatePattern;
    private string $defaultTimePattern;
    private string $defaultDatetimePattern;
    private ?string $groupingSeparator;

    /** @var array<string, callable> */
    private array $customFormatters = [];

    /** @var array<int, NumberFormatter> */
    private array $plainNumberFormatters = [];

    /** @var list<string> */
    public const BUILT_IN_FORMATTERS = [
        'money', 'decimal', 'percent', 'ordinal', 'spellOut', 'date', 'time', 'datetime',
        'timeago', 'duration', 'filesize', 'list', 'truncate',
    ];

    private const NBSP = "\u{a0}";

    private const MAX_PRECISION = 20;

    /** @var array<string, array{string, string}> */
    private const FRENCH_TIME_UNITS = [
        'second' => ['seconde', 'secondes'],
        'minute' => ['minute', 'minutes'],
        'hour' => ['heure', 'heures'],
        'day' => ['jour', 'jours'],
        'month' => ['mois', 'mois'],
        'year' => ['an', 'ans'],
    ];

    /** @var list<string> */
    private const ENGLISH_FILESIZE_UNITS = ['B', 'KB', 'MB', 'GB', 'TB', 'PB'];

    /** @var list<string> */
    private const FRENCH_FILESIZE_UNITS = ['o', 'ko', 'Mo', 'Go', 'To', 'Po'];

    /**
     * @param string      $locale             ICU locale identifier, such as en_US or fr_CA.
     * @param string|null $defaultCurrency    Three ASCII letters. Null or '' uses the locale's currency.
     * @param string      $defaultDatePattern Preset (short, medium, long, full) or ICU pattern, as the two that follow.
     * @param string|null $groupingSeparator  Thousands separator of money(), decimal(), percent() and ordinal(). Null
     *                                        keeps ICU's, '' disables grouping. In right-to-left text, only `,` `.`
     *                                        U+00A0 and U+202F keep the groups in order.
     * @throws FormatterException if $locale holds a NUL byte, the currency or separator is refused, or a default
     *         pattern is 'none' or blank.
     */
    public function __construct(
        string $locale = 'en_US',
        ?string $defaultCurrency = null,
        string $defaultDatePattern = 'medium',
        string $defaultTimePattern = 'short',
        string $defaultDatetimePattern = 'medium',
        ?string $groupingSeparator = null,
    ) {
        if (str_contains($locale, "\0")) {
            throw FormatterException::invalidLocale($locale);
        }
        self::assertSupportedPattern($defaultDatePattern);
        self::assertSupportedPattern($defaultTimePattern);
        self::assertSupportedPattern($defaultDatetimePattern);
        $this->locale = $locale;
        $this->french = Locale::getPrimaryLanguage($locale) === 'fr';
        $this->plainNumberLocale = $this->french ? $locale : 'en';
        $this->defaultCurrency = self::currencyCode($defaultCurrency);
        $this->defaultDatePattern = $defaultDatePattern;
        $this->defaultTimePattern = $defaultTimePattern;
        $this->defaultDatetimePattern = $defaultDatetimePattern;
        if ($groupingSeparator !== null && $groupingSeparator !== '') {
            $this->assertValidGroupingSeparator($groupingSeparator);
        }
        $this->groupingSeparator = $groupingSeparator;
    }

    public function getLocale(): string
    {
        return $this->locale;
    }

    public function getDefaultCurrency(): ?string
    {
        return $this->defaultCurrency;
    }

    public function getDefaultDatePattern(): string
    {
        return $this->defaultDatePattern;
    }

    public function getDefaultTimePattern(): string
    {
        return $this->defaultTimePattern;
    }

    public function getDefaultDatetimePattern(): string
    {
        return $this->defaultDatetimePattern;
    }

    /**
     * Formats an amount ("$1,234.50" in en_US) in $currency, else the default one, else the locale's own.
     * A locale without a country (en, fr) has none of its own.
     *
     * @param string|null $currency Three ASCII letters. Null or '' uses the default currency.
     *
     * @throws FormatterException When the currency is invalid, none applies, or ICU cannot format the amount.
     */
    public function money(float $amount, ?string $currency = null): string
    {
        $fmt = $this->groupedNumberFormatter(NumberFormatter::CURRENCY);
        $resolvedCurrency = self::currencyCode($currency)
            ?? $this->defaultCurrency
            ?? $this->nativeCurrency($fmt);

        $result = $fmt->formatCurrency($amount, $resolvedCurrency);

        if ($result === false) {
            throw FormatterException::formattingFailed('money', $fmt->getErrorMessage());
        }

        return $result;
    }

    /**
     * Formats a number with grouping and exactly $precision fraction digits (1234.5 gives "1,234.50").
     *
     * @throws FormatterException When $precision is outside 0 to 20, or when ICU cannot format the value.
     */
    public function decimal(float $value, int $precision = 2): string
    {
        $this->assertPrecision('decimal', $precision);
        $fmt = $this->groupedNumberFormatter(NumberFormatter::DECIMAL);
        $fmt->setAttribute(NumberFormatter::MIN_FRACTION_DIGITS, $precision);
        $fmt->setAttribute(NumberFormatter::MAX_FRACTION_DIGITS, $precision);

        $result = $fmt->format($value);
        if ($result === false) {
            throw FormatterException::formattingFailed('decimal', $fmt->getErrorMessage());
        }

        return $result;
    }

    /**
     * Formats a fraction as a percentage (0.85 gives "85%").
     *
     * @throws FormatterException When $precision is outside 0 to 20, or when ICU cannot format the value.
     */
    public function percent(float $value, int $precision = 0): string
    {
        $this->assertPrecision('percent', $precision);
        $fmt = $this->groupedNumberFormatter(NumberFormatter::PERCENT);
        $fmt->setAttribute(NumberFormatter::MIN_FRACTION_DIGITS, $precision);
        $fmt->setAttribute(NumberFormatter::MAX_FRACTION_DIGITS, $precision);

        $result = $fmt->format($value);
        if ($result === false) {
            throw FormatterException::formattingFailed('percent', $fmt->getErrorMessage());
        }

        return $result;
    }

    /**
     * Formats a number as an ordinal (e.g. "1st", "2nd", "3rd").
     *
     * @throws FormatterException When ICU cannot format the value.
     */
    public function ordinal(int $value): string
    {
        $fmt = new NumberFormatter($this->locale, NumberFormatter::ORDINAL);
        $result = $fmt->format($value);
        if ($result === false) {
            throw FormatterException::formattingFailed('ordinal', $fmt->getErrorMessage());
        }

        return $this->groupingSeparator === null ? $result : $this->replaceOrdinalGrouping($result);
    }

    /**
     * Spells out a number in words (e.g. 42 gives "forty-two").
     *
     * @throws FormatterException When ICU cannot format the value.
     */
    public function spellOut(float $value): string
    {
        $fmt = new NumberFormatter($this->locale, NumberFormatter::SPELLOUT);
        $result = $fmt->format($value);
        if ($result === false) {
            throw FormatterException::formattingFailed('spellOut', $fmt->getErrorMessage());
        }

        return $result;
    }

    /**
     * Formats a date. A null or blank $pattern uses the constructor default.
     *
     * @param mixed $date A DateTimeInterface, int Unix timestamp or strtotime() string, relative forms included.
     *
     * @throws FormatterException When the date is not supported, the pattern is 'none', or ICU cannot format it.
     */
    public function date(mixed $date, ?string $pattern = null): string
    {
        return $this->formatDateTime($date, $this->patternOrDefault($pattern, $this->defaultDatePattern), dateOnly: true);
    }

    /**
     * Formats a time. A null or blank $pattern uses the constructor default.
     *
     * @param mixed $time A DateTimeInterface, int Unix timestamp or strtotime() string.
     *
     * @throws FormatterException When the time is not supported, the pattern is 'none', or ICU cannot format it.
     */
    public function time(mixed $time, ?string $pattern = null): string
    {
        return $this->formatDateTime($time, $this->patternOrDefault($pattern, $this->defaultTimePattern), timeOnly: true);
    }

    /**
     * Formats a date and time. A null or blank $pattern uses the constructor default.
     *
     * @param mixed $datetime A DateTimeInterface, int Unix timestamp or strtotime() string.
     *
     * @throws FormatterException When the value is not supported, the pattern is 'none', or ICU cannot format it.
     */
    public function datetime(mixed $datetime, ?string $pattern = null): string
    {
        return $this->formatDateTime($datetime, $this->patternOrDefault($pattern, $this->defaultDatetimePattern));
    }

    /**
     * Formats the distance to now ("2 hours ago", "in 3 days", "just now"), in French for language fr, else English.
     *
     * @param mixed $datetime A DateTimeInterface, int Unix timestamp or strtotime() string.
     *
     * @throws FormatterException When the value is not a supported datetime.
     */
    public function timeago(mixed $datetime): string
    {
        $timestamp = $this->toTimestamp($datetime);
        $diff = time() - $timestamp;
        $absDiff = abs($diff);
        $isFuture = $diff < 0;

        [$value, $unit] = match (true) {
            $absDiff < 60 => [$absDiff, 'second'],
            $absDiff < 3600 => [(int) round($absDiff / 60), 'minute'],
            $absDiff < 86400 => [(int) round($absDiff / 3600), 'hour'],
            $absDiff < 2592000 => [(int) round($absDiff / 86400), 'day'],
            $absDiff < 31536000 => [(int) round($absDiff / 2592000), 'month'],
            default => [(int) round($absDiff / 31536000), 'year'],
        };

        $label = $this->timeUnit($unit, $value);

        if ($this->isFrench()) {
            if ($isFuture) {
                return sprintf('dans %d %s', $value, $label);
            }

            return $value === 0 ? "à l'instant" : sprintf('il y a %d %s', $value, $label);
        }

        if ($isFuture) {
            return sprintf('in %d %s', $value, $label);
        }

        return $value === 0 ? 'just now' : sprintf('%d %s ago', $value, $label);
    }

    /**
     * Formats seconds as "2h 10m 30s", or "2 h 10 min 30 s" for language fr (U+00A0 before units).
     * Negative values get a leading "-".
     */
    public function duration(int $seconds): string
    {
        $absSeconds = abs($seconds);
        $hours = (int) floor($absSeconds / 3600);
        $minutes = (int) floor(($absSeconds % 3600) / 60);
        $secs = $absSeconds % 60;

        [$hourUnit, $minuteUnit, $secondUnit, $separator] = $this->isFrench()
            ? ['h', 'min', 's', self::NBSP]
            : ['h', 'm', 's', ''];

        $parts = [];
        if ($hours > 0) {
            $parts[] = $hours . $separator . $hourUnit;
            $parts[] = $minutes . $separator . $minuteUnit;
            $parts[] = $secs . $separator . $secondUnit;
        } elseif ($minutes > 0) {
            $parts[] = $minutes . $separator . $minuteUnit;
            $parts[] = $secs . $separator . $secondUnit;
        } else {
            $parts[] = $secs . $separator . $secondUnit;
        }

        $result = implode(' ', $parts);
        return $seconds < 0 ? '-' . $result : $result;
    }

    /**
     * Formats a byte count in 1024-based units: "1.5 MB", or "1,5 Mo" for language fr (U+00A0 before the unit).
     *
     * @throws FormatterException When $precision is outside 0 to 20, or when ICU cannot format the value.
     */
    public function filesize(int $bytes, int $precision = 1): string
    {
        $this->assertPrecision('filesize', $precision);
        $isFrench = $this->isFrench();
        $units = $isFrench ? self::FRENCH_FILESIZE_UNITS : self::ENGLISH_FILESIZE_UNITS;
        $absBytes = abs($bytes);
        $index = 0;
        $value = (float) $absBytes;

        while ($value >= 1024 && $index < count($units) - 1) {
            $value /= 1024;
            $index++;
        }

        $formatted = $index === 0
            ? sprintf('%d', (int) $value)
            : $this->plainNumber($value, $precision, 'filesize');

        $separator = $isFrench ? self::NBSP : ' ';
        $prefix = $bytes < 0 ? '-' : '';
        return $prefix . $formatted . $separator . $units[$index];
    }

    /**
     * Joins items: "a, b, and c", or "a, b et c" for language fr.
     *
     * @param string[] $items
     * @param string   $type  'conjunction' or 'disjunction' (or). Any other value is a conjunction.
     */
    public function list(array $items, string $type = 'conjunction'): string
    {
        if ($items === []) {
            return '';
        }

        if (count($items) === 1) {
            return (string) reset($items);
        }

        $isFrench = $this->isFrench();
        $word = $type === 'disjunction' ? ($isFrench ? 'ou' : 'or') : ($isFrench ? 'et' : 'and');

        if (count($items) === 2) {
            return implode(' ' . $word . ' ', $items);
        }

        $last = array_pop($items);
        $serialComma = $isFrench ? '' : ',';
        return implode(', ', $items) . $serialComma . ' ' . $word . ' ' . $last;
    }

    /** Truncates to at most $length characters, $suffix included. A negative $length is 0. */
    public function truncate(string $value, int $length, string $suffix = '...'): string
    {
        $length = max(0, $length);

        if (mb_strlen($value) <= $length) {
            return $value;
        }

        $keep = $length - mb_strlen($suffix);

        if ($keep <= 0) {
            return mb_substr($suffix, 0, $length);
        }

        return mb_substr($value, 0, $keep) . $suffix;
    }

    /**
     * Registers a custom formatter. A built-in name, in any case, overrides that built-in.
     *
     * @param callable $formatter Receives the arguments given to format() and returns a string.
     */
    public function register(string $name, callable $formatter): void
    {
        $this->customFormatters[$this->builtInName($name) ?? $name] = $formatter;
    }

    /**
     * Whether format() runs a custom formatter for this name.
     */
    public function hasCustomFormatter(string $name): bool
    {
        return $this->resolveCustomFormatter($name) !== null;
    }

    /**
     * Whether format() can apply this name, as a custom or a built-in formatter.
     */
    public function has(string $name): bool
    {
        return $this->resolveCustomFormatter($name) !== null || $this->builtInName($name) !== null;
    }

    /** @return list<string> */
    public function getCustomFormatterNames(): array
    {
        return array_map(strval(...), array_keys($this->customFormatters));
    }

    /**
     * Applies a custom formatter, else the built-in of that name. Only built-in names ignore case.
     *
     * @throws FormatterException For an unknown name, or when a built-in formatter fails. A custom formatter's own
     *                            exception propagates; wrong built-in arguments throw TypeError or ArgumentCountError.
     */
    public function format(string $name, mixed ...$args): string
    {
        $custom = $this->resolveCustomFormatter($name);
        if ($custom !== null) {
            return (string) $custom(...$args);
        }

        $builtIn = $this->builtInName($name);
        if ($builtIn !== null) {
            return $this->$builtIn(...$args);
        }

        throw FormatterException::unknownFormatter($name, self::BUILT_IN_FORMATTERS);
    }

    private function groupedNumberFormatter(int $style): NumberFormatter
    {
        $fmt = new NumberFormatter($this->locale, $style);

        if ($this->groupingSeparator !== null) {
            $fmt->setSymbol(NumberFormatter::GROUPING_SEPARATOR_SYMBOL, $this->groupingSeparator);
            $fmt->setSymbol(NumberFormatter::MONETARY_GROUPING_SEPARATOR_SYMBOL, $this->groupingSeparator);
        }

        return $fmt;
    }

    /** @throws FormatterException */
    private function assertValidGroupingSeparator(string $separator): void
    {
        $refusal = FormatterInput::groupingSeparatorRefusal($separator);
        if ($refusal !== null) {
            throw FormatterException::invalidGroupingSeparator($refusal);
        }

        if (in_array($separator, $this->reservedSeparators(), true)) {
            throw FormatterException::reservedGroupingSeparator($this->locale);
        }
    }

    /**
     * @throws FormatterException When the precision is outside 0 to MAX_PRECISION.
     */
    private function assertPrecision(string $method, int $precision): void
    {
        if ($precision < 0 || $precision > self::MAX_PRECISION) {
            throw FormatterException::invalidPrecision($method, $precision, self::MAX_PRECISION);
        }
    }

    /** @throws FormatterException if the code is not three ASCII letters. */
    private static function currencyCode(?string $code): ?string
    {
        if ($code === null || $code === '') {
            return null;
        }

        if (!FormatterInput::isCurrencyCode($code)) {
            throw FormatterException::invalidCurrencyCode();
        }

        return $code;
    }

    /**
     * @return list<string>
     */
    private function reservedSeparators(): array
    {
        return [
            $this->localeSymbol(NumberFormatter::DECIMAL_SEPARATOR_SYMBOL),
            $this->localeSymbol(NumberFormatter::MONETARY_SEPARATOR_SYMBOL),
        ];
    }

    /** ICU ordinals ignore the grouping setting, so the locale's grouping character between digits is swapped. */
    private function replaceOrdinalGrouping(string $ordinal): string
    {
        $localeGrouping = $this->localeSymbol(NumberFormatter::GROUPING_SEPARATOR_SYMBOL);
        if ($localeGrouping === '') {
            return $ordinal;
        }

        return (string) preg_replace_callback(
            '/(?<=\p{Nd})' . preg_quote($localeGrouping, '/') . '(?=\p{Nd})/u',
            fn (): string => (string) $this->groupingSeparator,
            $ordinal,
        );
    }

    private function localeSymbol(int $symbol): string
    {
        return (new NumberFormatter($this->locale, NumberFormatter::DECIMAL))->getSymbol($symbol);
    }

    private function isFrench(): bool
    {
        return $this->french;
    }

    private function timeUnit(string $unit, int $value): string
    {
        if (!$this->isFrench()) {
            return $value === 1 ? $unit : $unit . 's';
        }

        [$singular, $plural] = self::FRENCH_TIME_UNITS[$unit];
        return $value <= 1 ? $singular : $plural;
    }

    /** @throws FormatterException When ICU cannot format the value. */
    private function plainNumber(float $value, int $precision, string $type): string
    {
        $fmt = $this->plainNumberFormatters[$precision] ??= $this->newPlainNumberFormatter($precision);

        $result = $fmt->format($value);
        if ($result === false) {
            throw FormatterException::formattingFailed($type, $fmt->getErrorMessage());
        }

        return $result;
    }

    private function newPlainNumberFormatter(int $precision): NumberFormatter
    {
        $fmt = new NumberFormatter($this->plainNumberLocale, NumberFormatter::DECIMAL);
        $fmt->setAttribute(NumberFormatter::GROUPING_USED, 0);
        $fmt->setAttribute(NumberFormatter::MIN_FRACTION_DIGITS, $precision);
        $fmt->setAttribute(NumberFormatter::MAX_FRACTION_DIGITS, $precision);

        return $fmt;
    }

    /**
     * ICU reports XXX for a locale without a currency.
     *
     * @throws FormatterException When the locale has no native currency.
     */
    private function nativeCurrency(NumberFormatter $fmt): string
    {
        $code = $fmt->getTextAttribute(NumberFormatter::CURRENCY_CODE);

        if ($code === '' || $code === 'XXX') {
            throw FormatterException::currencyRequired($this->locale);
        }

        return $code;
    }

    private function resolveCustomFormatter(string $name): ?callable
    {
        if (isset($this->customFormatters[$name])) {
            return $this->customFormatters[$name];
        }

        $builtIn = $this->builtInName($name);

        return $builtIn === null ? null : ($this->customFormatters[$builtIn] ?? null);
    }

    private function builtInName(string $name): ?string
    {
        foreach (self::BUILT_IN_FORMATTERS as $builtIn) {
            if (strcasecmp($builtIn, $name) === 0) {
                return $builtIn;
            }
        }

        return null;
    }

    private function formatDateTime(
        mixed $value,
        string $pattern,
        bool $dateOnly = false,
        bool $timeOnly = false,
    ): string {
        self::assertSupportedPattern($pattern);
        $timestamp = $this->toTimestamp($value);

        $presetMap = [
            'short' => IntlDateFormatter::SHORT,
            'medium' => IntlDateFormatter::MEDIUM,
            'long' => IntlDateFormatter::LONG,
            'full' => IntlDateFormatter::FULL,
        ];

        $preset = strtolower(trim($pattern));
        $isPreset = isset($presetMap[$preset]);

        if ($isPreset) {
            $dateType = $timeOnly ? IntlDateFormatter::NONE : $presetMap[$preset];
            $timeType = $dateOnly ? IntlDateFormatter::NONE : $presetMap[$preset];
            $fmt = new IntlDateFormatter($this->locale, $dateType, $timeType);
        } else {
            $fmt = new IntlDateFormatter(
                $this->locale,
                IntlDateFormatter::FULL,
                IntlDateFormatter::FULL,
                pattern: $pattern,
            );
        }

        $result = $fmt->format($timestamp);
        if ($result === false) {
            throw FormatterException::formattingFailed('datetime', $fmt->getErrorMessage());
        }

        return $result;
    }

    private function patternOrDefault(?string $pattern, string $default): string
    {
        return $pattern === null || trim($pattern) === '' ? $default : $pattern;
    }

    /**
     * @throws FormatterException When $pattern is 'none' in any case or blank.
     */
    private static function assertSupportedPattern(string $pattern): void
    {
        $refusal = FormatterInput::datePatternRefusal($pattern);
        if ($refusal !== null) {
            throw FormatterException::unsupportedDatePattern($pattern, $refusal);
        }
    }

    /** @throws FormatterException When the string cannot be parsed or the type is unsupported. */
    private function toTimestamp(mixed $value): int
    {
        if ($value instanceof DateTimeInterface) {
            return $value->getTimestamp();
        }

        if (is_int($value)) {
            return $value;
        }

        if (is_string($value)) {
            $ts = strtotime($value);
            if ($ts === false) {
                throw FormatterException::formattingFailed('datetime', sprintf(
                    'Unable to parse date string of %d bytes',
                    strlen($value),
                ));
            }
            return $ts;
        }

        throw FormatterException::formattingFailed('datetime', sprintf(
            'Unsupported date type: %s',
            get_debug_type($value),
        ));
    }
}
