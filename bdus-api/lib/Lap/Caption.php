<?php

/**
 * @copyright 2007-2026 Julian Bogdani
 * @license AGPL-3.0; see LICENSE
 */

declare(strict_types=1);

namespace Lap;

/**
 * Fills the caption template of a drawing.
 *
 *   {{name}}   a value
 *   [ … ]      with values in it: left out when one of them is empty, otherwise written without
 *              the brackets (not nested)
 *
 * Lines that end up empty are dropped. Only the template is read as syntax: whatever a value
 * contains is written as it is.
 */
final class Caption
{
    private const VALUE = '\{\{\s*([\w.]+)\s*\}\}';

    /** @param callable(string): string $value */
    public static function fill(string $template, callable $value): string
    {
        $lines = [];
        foreach (preg_split('/\R/u', $template) ?: [] as $line) {
            $line = preg_replace_callback(
                '/\[([^\[\]]*)\]|' . self::VALUE . '/u',
                static function (array $m) use ($value): string {
                    if (isset($m[2])) {
                        return $value($m[2]);
                    }
                    // Brackets with no value in them are just brackets.
                    if (!preg_match('/' . self::VALUE . '/u', $m[1])) {
                        return $m[0];
                    }
                    $empty = false;
                    $part  = preg_replace_callback('/' . self::VALUE . '/u', static function (array $v) use ($value, &$empty): string {
                        $text  = $value($v[1]);
                        $empty = $empty || $text === '';

                        return $text;
                    }, $m[1]);

                    return $empty ? '' : (string) $part;
                },
                $line
            );
            // A value on several lines stays on the one of its placeholder.
            $line = trim((string) preg_replace('/\s*\R\s*/u', ' ', (string) $line));
            $line !== '' && $lines[] = $line;
        }
        return implode("\n", $lines);
    }
}
