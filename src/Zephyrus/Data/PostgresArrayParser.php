<?php

declare(strict_types=1);

namespace Zephyrus\Data;

/**
 * Decodes the text form of a PostgreSQL array, as pdo_pgsql returns an array column.
 *
 * @internal
 */
final class PostgresArrayParser
{
    private const WHITESPACE = " \t\n\r\v\f";

    /**
     * Returns nested arrays of strings and nulls, or the literal itself when it is malformed.
     *
     * @return list<mixed>|string
     */
    public static function parse(string $literal): array|string
    {
        $pos = 0;

        // A lower bound other than 1 is printed as a prefix such as [0:1]={a,b}, not as an element.
        if (str_starts_with($literal, '[')) {
            $equals = strpos($literal, '=');

            if ($equals === false) {
                return $literal;
            }

            $pos = $equals + 1;
        }

        $array = self::readArray($literal, $pos);

        if ($array === false || $pos !== strlen($literal)) {
            return $literal;
        }

        return $array;
    }

    /**
     * @return list<mixed>|false
     */
    private static function readArray(string $literal, int &$pos): array|false
    {
        $length = strlen($literal);

        if ($pos >= $length || $literal[$pos] !== '{') {
            return false;
        }

        $pos++;
        $pos += strspn($literal, self::WHITESPACE, $pos);

        if ($pos < $length && $literal[$pos] === '}') {
            $pos++;

            return [];
        }

        $items = [];

        while (true) {
            $pos += strspn($literal, self::WHITESPACE, $pos);

            if ($pos >= $length) {
                return false;
            }

            if ($literal[$pos] === '{') {
                $item = self::readArray($literal, $pos);
            } elseif ($literal[$pos] === '"') {
                $item = self::readQuotedElement($literal, $pos);
            } else {
                $item = self::readUnquotedElement($literal, $pos);
            }

            if ($item === false) {
                return false;
            }

            $items[] = $item;
            $pos += strspn($literal, self::WHITESPACE, $pos);

            if ($pos >= $length) {
                return false;
            }

            if ($literal[$pos] === '}') {
                $pos++;

                return $items;
            }

            if ($literal[$pos] !== ',') {
                return false;
            }

            $pos++;
        }
    }

    /**
     * @return string|false
     */
    private static function readQuotedElement(string $literal, int &$pos): string|false
    {
        $length = strlen($literal);
        $value = '';
        $pos++;

        while (true) {
            $run = strcspn($literal, '"\\', $pos);
            $value .= substr($literal, $pos, $run);
            $pos += $run;

            if ($pos >= $length) {
                return false;
            }

            if ($literal[$pos] === '"') {
                $pos++;

                return $value;
            }

            if ($pos + 1 >= $length) {
                return false;
            }

            $value .= $literal[$pos + 1];
            $pos += 2;
        }
    }

    /**
     * @return string|null|false null for an unquoted NULL, false on a syntax error
     */
    private static function readUnquotedElement(string $literal, int &$pos): string|null|false
    {
        $length = strlen($literal);
        $value = '';
        $significant = 0;
        $escaped = false;

        while ($pos < $length) {
            $char = $literal[$pos];

            if ($char === ',' || $char === '}') {
                break;
            }

            if ($char === '{' || $char === '"') {
                return false;
            }

            if ($char === '\\') {
                if ($pos + 1 >= $length) {
                    return false;
                }

                $escaped = true;
                $value .= $literal[$pos + 1];
                $significant = strlen($value);
                $pos += 2;

                continue;
            }

            $value .= $char;
            $pos++;

            if (strpos(self::WHITESPACE, $char) === false) {
                $significant = strlen($value);
            }
        }

        $value = substr($value, 0, $significant);

        if ($value === '') {
            return false;
        }

        if (!$escaped && strcasecmp($value, 'NULL') === 0) {
            return null;
        }

        return $value;
    }
}
