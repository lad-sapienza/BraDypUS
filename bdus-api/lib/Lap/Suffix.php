<?php

/**
 * @copyright 2007-2026 Julian Bogdani
 * @license AGPL-3.0; see LICENSE
 */

declare(strict_types=1);

namespace Lap;

/**
 * How a project names several drawings of one object: the value of the record followed by a suffix
 * with a number, e.g. `-D{n}` for `INV_12-D1`, `INV_12-D2`. An empty form means no such suffix.
 */
final class Suffix
{
    public const DEFAULT = '-D{n}';

    private function __construct(private readonly string $form)
    {
    }

    /** @param array $settings of the plugin */
    public static function of(array $settings): self
    {
        return new self((string) ($settings['suffix'] ?? self::DEFAULT));
    }

    /**
     * The form as it can be stored: empty, or a short text with `{n}` once and something before it
     * (a bare number could not be told from the value itself).
     *
     * @throws LapException
     */
    public static function check(mixed $form): string
    {
        $form = is_string($form) ? trim($form) : null;
        if ($form === null || ($form !== '' && (mb_strlen($form) > 20 || substr_count($form, '{n}') !== 1
            || str_starts_with($form, '{n}') || preg_match('/[\x00-\x1F]/', $form)))) {
            throw new LapException('lap_suffix_invalid');
        }
        return $form;
    }

    /** @return array{0: string, 1: ?int} the text without the suffix, and its number */
    public function split(string $text): array
    {
        if ($this->form === '') {
            return [$text, null];
        }
        [$before, $after] = explode('{n}', $this->form);
        $pattern = '/^(.+?)\s*' . preg_quote($before, '/') . '(\d+)' . preg_quote($after, '/') . '$/iu';

        return preg_match($pattern, $text, $m) ? [$m[1], (int) $m[2]] : [$text, null];
    }

    /** The suffix of drawing number `$n`. Without a form: ` (n)`, to tell captions apart. */
    public function write(int $n): string
    {
        return $this->form === '' ? " ({$n})" : str_replace('{n}', (string) $n, $this->form);
    }
}
