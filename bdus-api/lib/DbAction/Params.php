<?php

/**
 * @copyright 2007-2026 Julian Bogdani
 * @license AGPL-3.0; see LICENSE
 */

namespace DbAction;

use DB\DBInterface;

/**
 * The values a user gives to an action, checked against its parameter definitions and typed, as
 * the function receives them in `p_params`.
 */
class Params
{
    public function __construct(private readonly DBInterface $db) {}

    /**
     * @param array $definitions the `params` of a registration
     * @param mixed $values      what the client sent: [name => value]
     * @return array<string,mixed> one entry per definition; null for an optional one left empty
     */
    public function resolve(array $definitions, mixed $values): array
    {
        $values ??= [];
        if (!is_array($values) || ($values !== [] && array_is_list($values))) {
            throw new ActionError('invalid_parameters', 'params');
        }
        if ($unknown = array_diff(array_keys($values), array_column($definitions, 'name'))) {
            throw new ActionError('invalid_parameters', 'params.' . reset($unknown));
        }
        $out = [];
        foreach ($definitions as $def) {
            $name  = $def['name'];
            $value = $values[$name] ?? null;
            if ($value === null || (is_string($value) && trim($value) === '')) {
                if (!empty($def['required'])) {
                    throw new ActionError('parameter_missing', "params.{$name}");
                }
                $out[$name] = null;
                continue;
            }
            $typed = is_scalar($value) ? $this->typed($def, $value) : null;
            if ($typed === null) {
                throw new ActionError('invalid_parameters', "params.{$name}");
            }
            $out[$name] = $typed;
        }
        return $out;
    }

    /** The value as its type says; null when it does not fit. */
    private function typed(array $def, int|float|string|bool $value): int|float|string|bool|null
    {
        switch ($def['type']) {
            case 'text':
                return (string) $value;
            case 'number':
                return !is_bool($value) && is_numeric($value) ? $value + 0 : null;
            case 'boolean':
                return filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            case 'date':
                $date = \DateTimeImmutable::createFromFormat('!Y-m-d', (string) $value);
                return $date && $date->format('Y-m-d') === (string) $value ? (string) $value : null;
            case 'select':
                foreach ($def['options'] ?? [] as $option) {
                    if ((string) $option['value'] === (string) $value) {
                        return $option['value'];
                    }
                }
                return null;
            case 'user':
                $id = filter_var($value, FILTER_VALIDATE_INT);
                return $id !== false && $this->exists('SELECT COUNT(*) AS n FROM bdus_users WHERE id = ?', [$id])
                    ? $id : null;
            case 'vocabulary':
                $term = (string) $value;
                return $this->exists(
                    'SELECT COUNT(*) AS n FROM bdus_vocabularies WHERE voc = ? AND def = ?',
                    [$def['vocabulary'] ?? '', $term]
                ) ? $term : null;
        }
        return null;
    }

    private function exists(string $sql, array $values): bool
    {
        return (int) ($this->db->query($sql, $values, 'read')[0]['n'] ?? 0) > 0;
    }
}
