<?php

/**
 * @copyright 2007-2026 Julian Bogdani
 * @license AGPL-3.0; see LICENSE
 */

namespace DbAction;

use Auth\Authorization;
use Auth\CurrentUser;
use Config\AutoFields;
use Config\Config;
use DB\DBException;
use DB\DBInterface;
use Monolog\Logger;

/**
 * Runs a registered action: one function call in one transaction, with a version of every record
 * it changed and a line in bdus_db_action_log.
 *
 * History only sees the selected records and their plugin rows: what the function does elsewhere
 * in the database is not versioned.
 */
class Runner
{
    /** Ids bound per statement. */
    private const CHUNK = 5000;

    public function __construct(
        private readonly DBInterface $db,
        private readonly Config $cfg,
        private readonly Registry $registry,
        private readonly ?Logger $log = null,
    ) {}

    /** The actions of table $tb the current user can run now. */
    public function available(string $tb): array
    {
        return array_values(array_filter(
            $this->registry->all(),
            fn(array $a) => $a['tb'] === $tb && $a['enabled'] && $a['status'] === 'ok' && $this->allowed($a)
        ));
    }

    /**
     * Runs a record action on record $id.
     *
     * @return array{changed: int, message: ?string}
     */
    public function runOnRecord(int $actionId, int $id, mixed $params): array
    {
        $action = $this->runnable($actionId, 'record');
        $params = (new Params($this->db))->resolve($action['params'], $params);

        return $this->execute($action, [$id], $params);
    }

    /**
     * Runs a group action on every record of $search. $expected is the number the user was shown
     * and confirmed: if the search now gives another one, nothing is run.
     *
     * @return array{changed: int, message: ?string}
     */
    public function runOnSelection(int $actionId, mixed $search, mixed $expected, mixed $params): array
    {
        $action = $this->runnable($actionId, 'group');
        $params = (new Params($this->db))->resolve($action['params'], $params);

        $expected = filter_var($expected, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($expected === false) {
            throw new ActionError('parameter_missing', 'expected_count');
        }
        $max = $this->maxRecords($action);
        $selection = (new Selection($this->db, $this->cfg))->resolve($action['tb'], $search, $max);
        if ($selection['count'] > $max) {
            throw new ActionError('too_many_records', (string) $selection['count']);
        }
        if ($selection['count'] !== $expected) {
            throw new ActionError('count_changed', (string) $selection['count']);
        }

        return $this->execute($action, $selection['ids'], $params);
    }

    /**
     * How many records a group action would run on, to be shown before it is confirmed.
     *
     * @return array{count: int, max_records: int}
     */
    public function preview(int $actionId, mixed $search): array
    {
        $action = $this->runnable($actionId, 'group');
        $max    = $this->maxRecords($action);

        return [
            'count'       => (new Selection($this->db, $this->cfg))->resolve($action['tb'], $search, $max)['count'],
            'max_records' => $max,
        ];
    }

    private function maxRecords(array $action): int
    {
        return $action['max_records'] ?? Registry::DEFAULT_MAX_RECORDS;
    }

    /** The registration $actionId, if the current user can run it now as a $scope action. */
    private function runnable(int $actionId, string $scope): array
    {
        if (!$this->registry->supported()) {
            throw new ActionError('engine_not_supported');
        }
        $action = $this->registry->find($actionId);
        if ($action === null) {
            throw new ActionError('db_action_not_found');
        }
        if (!$this->allowed($action)) {
            throw new ActionError('not_enough_privilege');
        }
        if (!$action['enabled']) {
            throw new ActionError('db_action_disabled');
        }
        // Checked again at every run: the function may have been replaced or dropped since.
        if ($action['status'] !== 'ok') {
            throw new ActionError($action['status'], $action['fn']);
        }
        if ($action['scope'] !== $scope) {
            throw new ActionError('invalid_parameters', 'scope');
        }
        return $action;
    }

    /**
     * People only (no API key), of the action's level or higher, with the application open:
     * `admin` is false on a frozen application for everybody, `enter` on an `off` one for all
     * but the super admin.
     */
    private function allowed(array $action): bool
    {
        return !CurrentUser::isApiKey()
            && Authorization::can('admin')
            && Authorization::can('enter')
            && CurrentUser::privilege() <= $action['min_level'];
    }

    private function execute(array $action, array $ids, array $params): array
    {
        $tb      = $action['tb'];
        $timeout = $action['timeout_s'] ?? Registry::DEFAULT_TIMEOUT_S;
        $started = hrtime(true);
        $restore = null;
        set_time_limit($timeout + 60);

        $this->db->beginTransaction();
        try {
            $before = $this->read($tb, $ids);
            if (count($before) !== count($ids)) {
                throw new ActionError('record_not_found');
            }
            $restore = $this->limitTime($timeout);
            $message = $this->call($action, $ids, $params);
            $changed = $this->keepHistorySafely($tb, $before);
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            $error = $this->asActionError($e);
            if ($error->errorCode !== 'record_not_found') {
                $detail = $e instanceof DBException ? $e->getPrevious()?->getMessage() : $e->getMessage();
                $this->write($action, $ids, $params, $error->errorCode, $detail, 0, $started);
            }
            throw $error;
        } finally {
            if ($restore) {
                $restore();
            }
        }

        $this->write($action, $ids, $params, 'success', $message, $changed, $started);
        return ['changed' => $changed, 'message' => $message];
    }

    /**
     * The selected records as they are now, core row and plugin rows, keyed by id. The core rows
     * stay locked until the end of the transaction, and are read as they are in the database, not
     * as the transaction first saw them (MariaDB's repeatable read).
     *
     * @return array<int, array{core: array, plugins: array<string, array>}>
     */
    private function read(string $tb, array $ids): array
    {
        $plugins = $this->cfg->get("tables.{$tb}.plugin") ?: [];
        $out = [];
        foreach (array_chunk($ids, self::CHUNK) as $chunk) {
            $in   = $this->placeholders($chunk);
            $rows = $this->db->query("SELECT * FROM {$tb} WHERE id IN ({$in}) FOR UPDATE", $chunk, 'read') ?: [];
            foreach ($rows as $row) {
                $out[(int) $row['id']] = ['core' => $row, 'plugins' => array_fill_keys($plugins, [])];
            }
            foreach ($plugins as $plugin) {
                $children = $this->db->query(
                    "SELECT * FROM {$plugin} WHERE id_link IN ({$in}) ORDER BY id",
                    $chunk,
                    'read'
                ) ?: [];
                foreach ($children as $child) {
                    if (isset($out[(int) $child['id_link']])) {
                        $out[(int) $child['id_link']]['plugins'][$plugin][] = $child;
                    }
                }
            }
        }
        return $out;
    }

    private function placeholders(array $values): string
    {
        return implode(', ', array_fill(0, count($values), '?'));
    }

    /** Calls the function; returns the message of its answer. */
    private function call(array $action, array $ids, array $params): ?string
    {
        $pgsql  = $this->db->getEngine() === 'pgsql';
        $record = $action['scope'] === 'record';

        // The name was matched against the database catalogue (Registry::find); it is quoted all
        // the same. Ids and values are always bound.
        $sql = $pgsql
            ? 'SELECT "' . $action['fn'] . '"(CAST(? AS ' . ($record ? 'bigint' : 'bigint[]') . '), CAST(? AS jsonb), CAST(? AS jsonb)) AS result'
            : 'SELECT `' . $action['fn'] . '`(?, ?, ?) AS result';
        $target = $record ? $ids[0] : ($pgsql ? '{' . implode(',', $ids) . '}' : json_encode($ids));

        $rows = $this->db->query(
            $sql,
            [$target, json_encode((object) $params, JSON_UNESCAPED_UNICODE), json_encode($this->caller($action), JSON_UNESCAPED_UNICODE)],
            'read'
        );
        $answer = json_decode((string) ($rows[0]['result'] ?? ''), true);

        return is_array($answer) && is_string($answer['message'] ?? null) ? $answer['message'] : null;
    }

    /** What the function is told about who calls it. */
    private function caller(array $action): array
    {
        $groups = $this->db->query(
            'SELECT group_id FROM bdus_user_groups WHERE user_id = ? ORDER BY group_id',
            [CurrentUser::id()],
            'read'
        ) ?: [];

        return [
            'id'     => CurrentUser::id(),
            'name'   => CurrentUser::get('name'),
            'email'  => CurrentUser::get('email'),
            'level'  => CurrentUser::privilege(),
            'groups' => array_map(fn($g) => (int) $g['group_id'], $groups),
            'app'    => CurrentUser::get('app'),
            'action' => $action['fn'],
        ];
    }

    /** keepHistory(), whose failures are BraDypUS's own and must not read as the function's. */
    private function keepHistorySafely(string $tb, array $before): int
    {
        try {
            return $this->keepHistory($tb, $before, $this->read($tb, array_keys($before)));
        } catch (\Throwable $e) {
            $this->log?->error($e);
            throw new ActionError('db_action_failed');
        }
    }

    /**
     * Saves the earlier state of every record that changed or disappeared, and stamps the
     * system fields of the changed ones. A version that cannot be saved aborts the action.
     *
     * @return int records changed or deleted
     */
    private function keepHistory(string $tb, array $before, array $after): int
    {
        $changed = 0;
        $updated = [];
        foreach ($before as $id => $state) {
            $now = $after[$id] ?? null;
            if ($now === $state) {
                continue;
            }
            $changed++;
            $this->db->saveSnapshot($tb, $id, $state, $now === null ? 'delete' : 'update', true);
            if ($now !== null) {
                $updated[] = $id;
            }
        }
        if ($stamp = AutoFields::stamp($this->cfg, $tb, false)) {
            $set = implode(', ', array_map(fn($f) => "{$f} = ?", array_keys($stamp)));
            foreach (array_chunk($updated, self::CHUNK) as $chunk) {
                $this->db->query(
                    "UPDATE {$tb} SET {$set} WHERE id IN ({$this->placeholders($chunk)})",
                    [...array_values($stamp), ...$chunk],
                    'boolean'
                );
            }
        }
        return $changed;
    }

    /**
     * Limits how long the call may take. Returns what puts the connection back, if anything has
     * to be. PostgreSQL's setting ends with the transaction. Oracle MySQL has no limit for a
     * statement that writes.
     */
    private function limitTime(int $seconds): ?\Closure
    {
        if ($this->db->getEngine() === 'pgsql') {
            $this->db->query('SET LOCAL statement_timeout = ' . $seconds * 1000, [], 'boolean');
            return null;
        }
        $version = $this->db->query('SELECT VERSION() AS v', [], 'read');
        if (!str_contains((string) ($version[0]['v'] ?? ''), 'MariaDB')) {
            return null;
        }
        $previous = (float) $this->db->query('SELECT @@SESSION.max_statement_time AS t', [], 'read')[0]['t'];
        $this->db->query('SET SESSION max_statement_time = ' . $seconds, [], 'boolean');
        return fn() => $this->db->query('SET SESSION max_statement_time = ' . sprintf('%F', $previous), [], 'boolean');
    }

    private function asActionError(\Throwable $e): ActionError
    {
        if ($e instanceof ActionError) {
            return $e;
        }
        $this->log?->error($e);
        if (!$e instanceof DBException) {
            return new ActionError('db_action_failed');
        }
        $info = $e->getPrevious() instanceof \PDOException ? $e->getPrevious()->errorInfo : null;
        // 57014: PostgreSQL query_canceled; 1969: MariaDB max_statement_time exceeded.
        if (($info[0] ?? '') === '57014' || (int) ($info[1] ?? 0) === 1969) {
            return new ActionError('db_action_timeout');
        }
        // The message of a RAISE / SIGNAL is meant for the user; other database messages are not.
        return new ActionError('db_action_function_error', $e->getRuleMessage());
    }

    private function write(array $action, array $ids, array $params, string $status, ?string $message, int $changed, int $started): void
    {
        try {
            $this->db->query(
                'INSERT INTO bdus_db_action_log (action_id, fn, tb, userid, time, params, ids, n_records, n_changed, status, message, duration_ms)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [
                    $action['id'], $action['fn'], $action['tb'], CurrentUser::id(), time(),
                    json_encode((object) $params, JSON_UNESCAPED_UNICODE), json_encode($ids),
                    count($ids), $changed, $status, $message,
                    intdiv(hrtime(true) - $started, 1_000_000),
                ],
                'boolean'
            );
        } catch (\Throwable $e) {
            // The action is already done (or undone): a missing log line must not say otherwise.
            $this->log?->error($e);
        }
    }

    /** The log, newest first. */
    public function history(int $page, int $perPage): array
    {
        $total = (int) $this->db->query('SELECT COUNT(*) AS n FROM bdus_db_action_log', [], 'read')[0]['n'];
        $rows  = $this->db->query(
            'SELECT l.*, u.name AS user_name FROM bdus_db_action_log l LEFT JOIN bdus_users u ON u.id = l.userid
              ORDER BY l.id DESC LIMIT ' . $perPage . ' OFFSET ' . ($page - 1) * $perPage,
            [],
            'read'
        ) ?: [];
        foreach ($rows as &$row) {
            $row['params'] = json_decode((string) $row['params'], true);
            $row['ids']    = json_decode((string) $row['ids'], true);
        }
        return ['total' => $total, 'rows' => $rows];
    }
}
