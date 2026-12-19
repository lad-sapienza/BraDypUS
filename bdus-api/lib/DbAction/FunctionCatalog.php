<?php

/**
 * @copyright 2007-2026 Julian Bogdani
 * @license AGPL-3.0; see LICENSE
 */

namespace DbAction;

use DB\DBInterface;

/**
 * The functions of the application's database that can be an action, read from the database
 * catalogue. An action takes three arguments and answers one JSON value:
 *
 *  - PostgreSQL: record `(bigint, jsonb, jsonb) returns jsonb`, group `(bigint[], jsonb, jsonb)`
 *  - MariaDB / MySQL: record `(bigint, json, json) returns json`, group `(json, json, json)`
 *    (MariaDB reports `json` as `longtext`)
 *
 * Procedures are never listed: only a function guarantees that the call is one transaction.
 * SQLite has no stored functions.
 */
class FunctionCatalog
{
    public const SCOPES = ['record', 'group'];

    public function __construct(private readonly DBInterface $db) {}

    public function supported(): bool
    {
        return in_array($this->db->getEngine(), ['pgsql', 'mysql'], true);
    }

    /** @return array<int, array{name: string, scope: string}> usable functions, by name */
    public function usable(): array
    {
        $out = [];
        foreach ($this->signatures() as $name => $list) {
            foreach ($list as [$args, $return]) {
                $scope = $this->scopeOf($args, $return);
                if ($scope !== null) {
                    $out["{$name}\0{$scope}"] = ['name' => (string) $name, 'scope' => $scope];
                }
            }
        }
        ksort($out);
        return array_values($out);
    }

    /** `ok`, `function_missing` (no function of that name) or `bad_signature`. */
    public function check(string $name, string $scope): string
    {
        $list = $this->signatures()[$name] ?? null;
        if ($list === null) {
            return 'function_missing';
        }
        foreach ($list as [$args, $return]) {
            if ($this->scopeOf($args, $return) === $scope) {
                return 'ok';
            }
        }
        return 'bad_signature';
    }

    /** @param string[] $args argument types as the catalogue names them */
    private function scopeOf(array $args, string $return): ?string
    {
        if (count($args) !== 3) {
            return null;
        }
        if ($this->db->getEngine() === 'pgsql') {
            if ($return !== 'jsonb' || $args[1] !== 'jsonb' || $args[2] !== 'jsonb') {
                return null;
            }
            return match ($args[0]) {
                'bigint'   => 'record',
                'bigint[]' => 'group',
                default    => null,
            };
        }
        $json = ['json', 'longtext'];
        if (!in_array($return, $json, true) || !in_array($args[1], $json, true) || !in_array($args[2], $json, true)) {
            return null;
        }
        if ($args[0] === 'bigint') {
            return 'record';
        }
        return in_array($args[0], $json, true) ? 'group' : null;
    }

    /**
     * Every function of the application's schema, overloads included.
     *
     * @return array<string, array<int, array{0: string[], 1: string}>> name => [[argument types, return type]]
     */
    private function signatures(): array
    {
        return match ($this->db->getEngine()) {
            'pgsql' => $this->pgsqlSignatures(),
            'mysql' => $this->mysqlSignatures(),
            default => [],
        };
    }

    private function pgsqlSignatures(): array
    {
        $rows = $this->db->query(
            "SELECT p.proname AS name, format_type(p.prorettype, NULL) AS ret,
                    (SELECT string_agg(format_type(a.t, NULL), ',' ORDER BY a.o)
                       FROM unnest(CAST(p.proargtypes AS oid[])) WITH ORDINALITY AS a(t, o)) AS args
               FROM pg_proc p
               JOIN pg_namespace n ON n.oid = p.pronamespace
              WHERE n.nspname = current_schema()
                AND p.prokind = 'f' AND NOT p.proretset AND p.proargmodes IS NULL",
            [],
            'read'
        ) ?: [];

        $out = [];
        foreach ($rows as $r) {
            $out[$r['name']][] = [explode(',', (string) $r['args']), (string) $r['ret']];
        }
        return $out;
    }

    private function mysqlSignatures(): array
    {
        // Position 0 is the return value.
        $rows = $this->db->query(
            "SELECT r.routine_name AS name, p.ordinal_position AS pos, p.data_type AS type
               FROM information_schema.routines r
               JOIN information_schema.parameters p
                 ON p.specific_schema = r.routine_schema AND p.specific_name = r.specific_name
                    AND p.routine_type = r.routine_type
              WHERE r.routine_schema = DATABASE() AND r.routine_type = 'FUNCTION'
              ORDER BY r.routine_name, p.ordinal_position",
            [],
            'read'
        ) ?: [];

        $args = [];
        $returns = [];
        foreach ($rows as $r) {
            if ((int) $r['pos'] === 0) {
                $returns[$r['name']] = strtolower((string) $r['type']);
            } else {
                $args[$r['name']][] = strtolower((string) $r['type']);
            }
        }

        $out = [];
        foreach ($returns as $name => $return) {
            $out[$name][] = [$args[$name] ?? [], $return];
        }
        return $out;
    }
}
