<?php

/**
 * @copyright 2007-2026 Julian Bogdani
 * @license AGPL-3.0; see LICENSE
 */

namespace DbAction;

use Config\Config;
use DB\DBInterface;
use DB\System\Manage;

/**
 * The database functions an application offers as actions (bdus_db_actions, M066). Only what is
 * registered here can ever be run: never a function "by name, if it exists".
 */
class Registry
{
    public const PARAM_TYPES = ['text', 'number', 'boolean', 'date', 'select', 'user', 'vocabulary'];

    /** Minimum level an action can ask for: super admin or admin. */
    public const LEVELS = [\Auth\Authorization::SUPERADM, \Auth\Authorization::ADM];

    /** Limits of an action that states none. */
    public const DEFAULT_MAX_RECORDS = 500;
    public const DEFAULT_TIMEOUT_S   = 30;
    /**
     * The most records an action may declare: their states are held in memory to be compared,
     * about 140 MB at this size.
     */
    public const MAX_RECORDS = 20000;

    private const TB = 'bdus_db_actions';

    private readonly FunctionCatalog $catalog;

    public function __construct(
        private readonly DBInterface $db,
        private readonly Config $cfg,
        ?FunctionCatalog $catalog = null,
    ) {
        $this->catalog = $catalog ?? new FunctionCatalog($db);
    }

    public function supported(): bool
    {
        return $this->catalog->supported();
    }

    /** @return array<int, array{name: string, scope: string}> */
    public function functions(): array
    {
        return $this->catalog->usable();
    }

    /** Every registration, each with its `status`: ok, table_missing, function_missing, bad_signature. */
    public function all(): array
    {
        $rows = $this->db->query(
            'SELECT * FROM ' . self::TB . ' ORDER BY position, id',
            [],
            'read'
        ) ?: [];
        return array_map(fn(array $row) => $this->present($row), $rows);
    }

    public function find(int $id): ?array
    {
        $rows = $this->db->query('SELECT * FROM ' . self::TB . ' WHERE id = ?', [$id], 'read');
        return $rows ? $this->present($rows[0]) : null;
    }

    public function create(array $input): array
    {
        $data = $this->validate($input);
        $this->refuseDuplicate($data, null);
        if (!array_key_exists('position', $input)) {
            $max = $this->db->query('SELECT MAX(position) AS p FROM ' . self::TB, [], 'read');
            $data['position'] = (int) ($max[0]['p'] ?? 0) + 1;
        }
        $data['created_by'] = \Auth\CurrentUser::id();
        $data['created_at'] = time();

        $id = (int) $this->db->query(
            'INSERT INTO ' . self::TB . ' (' . implode(', ', array_keys($data)) . ') VALUES ('
                . implode(', ', array_fill(0, count($data), '?')) . ')',
            array_values($data),
            'id'
        );
        return $this->find($id);
    }

    /** Replaces the definition of registration $id; null when there is none. */
    public function update(int $id, array $input): ?array
    {
        $current = $this->find($id);
        if ($current === null) {
            return null;
        }
        $data = $this->validate($input);
        $this->refuseDuplicate($data, $id);
        if (!array_key_exists('position', $input)) {
            $data['position'] = $current['position'];
        }
        $this->db->query(
            'UPDATE ' . self::TB . ' SET ' . implode(', ', array_map(fn($k) => "{$k} = ?", array_keys($data)))
                . ' WHERE id = ?',
            [...array_values($data), $id],
            'boolean'
        );
        return $this->find($id);
    }

    public function delete(int $id): bool
    {
        if ($this->find($id) === null) {
            return false;
        }
        $this->db->query('DELETE FROM ' . self::TB . ' WHERE id = ?', [$id], 'boolean');
        return true;
    }

    /** Registrations follow their table (the log keeps the name it had). */
    public static function renameTable(DBInterface $db, string $oldName, string $newName): void
    {
        if ((new Manage($db))->tableExists(self::TB)) {
            $db->query('UPDATE ' . self::TB . ' SET tb = ? WHERE tb = ?', [$newName, $oldName], 'boolean');
        }
    }

    public static function deleteTable(DBInterface $db, string $name): void
    {
        if ((new Manage($db))->tableExists(self::TB)) {
            $db->query('DELETE FROM ' . self::TB . ' WHERE tb = ?', [$name], 'boolean');
        }
    }

    private function present(array $row): array
    {
        $params = json_decode((string) ($row['params'] ?? ''), true);
        $action = [
            'id'          => (int) $row['id'],
            'fn'          => (string) $row['fn'],
            'label'       => (string) $row['label'],
            'description' => $row['description'] ?? null,
            'tb'          => (string) $row['tb'],
            'scope'       => (string) $row['scope'],
            'min_level'   => (int) $row['min_level'],
            'params'      => is_array($params) ? $params : [],
            'max_records' => isset($row['max_records']) ? (int) $row['max_records'] : null,
            'timeout_s'   => isset($row['timeout_s']) ? (int) $row['timeout_s'] : null,
            'enabled'     => (bool) $row['enabled'],
            'position'    => (int) $row['position'],
        ];
        $action['status'] = $this->cfg->get("tables.{$action['tb']}")
            ? $this->catalog->check($action['fn'], $action['scope'])
            : 'table_missing';
        return $action;
    }

    /** @return array<string, mixed> the columns of a registration, checked */
    private function validate(array $input): array
    {
        if (!$this->catalog->supported()) {
            throw new ActionError('engine_not_supported');
        }

        $fn    = $this->text($input, 'fn', true);
        $label = $this->text($input, 'label', true);
        $tb    = $this->text($input, 'tb', true);
        $scope = $this->text($input, 'scope', true);

        if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,62}$/', $fn)) {
            throw new ActionError('invalid_parameters', 'fn');
        }
        if (!in_array($scope, FunctionCatalog::SCOPES, true)) {
            throw new ActionError('invalid_parameters', 'scope');
        }
        // A real, writable table of the project: not a system table, a plugin or a view.
        if (!in_array($tb, $this->cfg->get('tables.*.name') ?: [], true)
            || str_starts_with($tb, 'bdus_')
            || $this->cfg->get("tables.{$tb}.is_plugin")
            || $this->cfg->get("tables.{$tb}.is_view")) {
            throw new ActionError('invalid_parameters', 'tb');
        }
        $status = $this->catalog->check($fn, $scope);
        if ($status !== 'ok') {
            throw new ActionError($status, $fn);
        }

        $level = $input['min_level'] ?? \Auth\Authorization::ADM;
        if (!in_array((int) $level, self::LEVELS, true)) {
            throw new ActionError('invalid_parameters', 'min_level');
        }

        $params = $this->validateParams($input['params'] ?? []);

        return [
            'fn'          => $fn,
            'label'       => $label,
            'description' => $this->text($input, 'description', false),
            'tb'          => $tb,
            'scope'       => $scope,
            'min_level'   => (int) $level,
            'params'      => $params ? json_encode($params, JSON_UNESCAPED_UNICODE) : null,
            'max_records' => $this->limit($input, 'max_records', self::MAX_RECORDS),
            'timeout_s'   => $this->limit($input, 'timeout_s', 600),
            'enabled'     => filter_var($input['enabled'] ?? true, FILTER_VALIDATE_BOOLEAN) ? 1 : 0,
            'position'    => (int) ($input['position'] ?? 0),
        ];
    }

    /** The parameters the user is asked for, in the order they are asked. */
    private function validateParams(mixed $params): array
    {
        if ($params === null) {
            return [];
        }
        if (!is_array($params) || !array_is_list($params)) {
            throw new ActionError('invalid_parameters', 'params');
        }
        $out = [];
        foreach ($params as $i => $p) {
            $where = "params[{$i}]";
            if (!is_array($p)) {
                throw new ActionError('invalid_parameters', $where);
            }
            $name = $this->text($p, 'name', true);
            $type = $this->text($p, 'type', true);
            if (!preg_match('/^[a-z][a-z0-9_]{0,62}$/', $name) || isset($out[$name])) {
                throw new ActionError('invalid_parameters', "{$where}.name");
            }
            if (!in_array($type, self::PARAM_TYPES, true)) {
                throw new ActionError('invalid_parameters', "{$where}.type");
            }
            $def = [
                'name'     => $name,
                'label'    => $this->text($p, 'label', true),
                'type'     => $type,
                'required' => filter_var($p['required'] ?? false, FILTER_VALIDATE_BOOLEAN),
            ];
            if ($type === 'select') {
                $def['options'] = $this->validateOptions($p['options'] ?? null, "{$where}.options");
            }
            if ($type === 'vocabulary') {
                $def['vocabulary'] = $this->text($p, 'vocabulary', true);
                $found = $this->db->query(
                    'SELECT COUNT(*) AS n FROM bdus_vocabularies WHERE voc = ?',
                    [$def['vocabulary']],
                    'read'
                );
                if ((int) ($found[0]['n'] ?? 0) === 0) {
                    throw new ActionError('invalid_parameters', "{$where}.vocabulary");
                }
            }
            $out[$name] = $def;
        }
        return array_values($out);
    }

    private function validateOptions(mixed $options, string $where): array
    {
        if (!is_array($options) || !array_is_list($options) || $options === []) {
            throw new ActionError('invalid_parameters', $where);
        }
        return array_map(function (mixed $o) use ($where): array {
            $value = is_array($o) ? ($o['value'] ?? null) : null;
            $label = is_array($o) ? ($o['label'] ?? null) : null;
            if (!is_scalar($value) || (string) $value === '' || !is_string($label) || trim($label) === '') {
                throw new ActionError('invalid_parameters', $where);
            }
            return ['value' => $value, 'label' => trim($label)];
        }, $options);
    }

    /** A trimmed string of $input; null when it is empty and not required. */
    private function text(array $input, string $key, bool $required): ?string
    {
        $value = $input[$key] ?? null;
        if ($value !== null && !is_string($value)) {
            throw new ActionError('invalid_parameters', $key);
        }
        $value = trim((string) $value);
        if ($value === '') {
            if ($required) {
                throw new ActionError('parameter_missing', $key);
            }
            return null;
        }
        return $value;
    }

    /** An optional positive limit up to $max; null = the application default. */
    private function limit(array $input, string $key, int $max): ?int
    {
        $value = $input[$key] ?? null;
        if ($value === null || $value === '') {
            return null;
        }
        $int = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => $max]]);
        if ($int === false) {
            throw new ActionError('invalid_parameters', $key);
        }
        return $int;
    }

    private function refuseDuplicate(array $data, ?int $except): void
    {
        $rows = $this->db->query(
            'SELECT id FROM ' . self::TB . ' WHERE fn = ? AND tb = ? AND scope = ?',
            [$data['fn'], $data['tb'], $data['scope']],
            'read'
        ) ?: [];
        foreach ($rows as $row) {
            if ((int) $row['id'] !== $except) {
                throw new ActionError('db_action_duplicate');
            }
        }
    }
}
