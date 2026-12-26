<?php

namespace Bdus\Controllers;

/**
 * @copyright 2007-2025 Julian Bogdani
 * @license AGPL-3.0; see LICENSE
 *
 * v5 API key management controller.
 *
 * This controller manages REST API keys for authenticated (logged-in) admin
 * users through the Vue config UI.  The public REST API itself lives in
 * lib/API/V1/ and is completely separate from this controller.
 *
 * All endpoints require admin privilege (\Auth\Authorization::can('admin')).
 * Plain-text keys are generated here and returned ONCE — they are never
 * stored.  Only the SHA-256 hash is persisted in {prefix}api_keys.
 */

use \DB\System\Manage;

class Api extends \Bdus\Controller
{
    // ── v5 methods ────────────────────────────────────────────────────────────

    /**
     * GET — list all API keys for this app (key_hash excluded).
     *
     * Response: { status: 'success', keys: [ {...}, ... ] }
     */
    public function listKeys(): void
    {
        if (!\Auth\Authorization::can('admin')) {
            $this->returnJson(['status' => 'error', 'code' => 'not_enough_privilege']);
            return;
        }

        // `SELECT *`, not the columns the structure declares: the list must work before the
        // migration that adds the newest one (disabled_at, M055) has run.
        $rows = $this->db->query('SELECT * FROM bdus_api_keys ORDER BY created_at DESC', [], 'read') ?: [];

        $groups = [];
        try {
            foreach ($this->db->query('SELECT id, name FROM bdus_groups', [], 'read') ?: [] as $g) {
                $groups[(int) $g['id']] = $g['name'];
            }
        } catch (\Throwable $e) {
            // groups table missing (migration pending): no group names
        }

        $users = [];
        foreach ($this->db->query('SELECT id, name FROM bdus_users', [], 'read') ?: [] as $u) {
            $users[(int) $u['id']] = $u['name'];
        }

        $result = array_map(function (array $r) use ($groups, $users): array {
            unset($r['key_hash']);
            $r['disabled_at'] = $r['disabled_at'] ?? null;   // column added by M055
            $r['legacy_privilege'] = isset($r['legacy_privilege']) ? (int) $r['legacy_privilege'] : null;   // M058
            $r['is_revoked']  = !empty($r['revoked_at']);
            $r['is_disabled'] = !empty($r['disabled_at']);
            $r['is_active']   = !$r['is_revoked'] && !$r['is_disabled'];
            $r['group_id']   = !empty($r['group_id']) ? (int) $r['group_id'] : null;
            $r['group_name'] = $r['group_id'] ? ($groups[$r['group_id']] ?? null) : null;
            $r['user_id']    = !empty($r['user_id']) ? (int) $r['user_id'] : null;   // M069
            $r['user_name']  = $r['user_id'] ? ($users[$r['user_id']] ?? null) : null;
            $r['read_only']  = !empty($r['read_only']);
            return $r;
        }, $rows);

        $this->returnJson(['status' => 'success', 'keys' => $result]);
    }

    /**
     * POST { label, privilege?, group_id?, user_id?, read_only? } — create a new API key and
     * return the plain-text key ONCE. With `user_id` the key belongs to that user: it has their
     * level and groups (no `privilege` or `group_id` of its own) and is read-only unless
     * `read_only` is false.
     *
     * Response: { status: 'success', code: 'ok_api_key_created', id, label, key }
     */
    public function createKey(): void
    {
        if (!\Auth\Authorization::can('admin')) {
            $this->returnJson(['status' => 'error', 'code' => 'not_enough_privilege']);
            return;
        }

        $label = trim($this->post['label'] ?? '');
        if (!$label) {
            $this->returnJson([
                'status' => 'error',
                'code'   => 'parameter_missing',
                'detail' => 'label',
            ]);
            return;
        }

        // Privilege defaults to READ (30). ENTER (39) is the tier of a key whose whole access
        // comes from its group; the rules are the same when a key is edited (checkAccess()).
        $privilege = isset($this->post['privilege'])
            ? (int) $this->post['privilege']
            : \Auth\Authorization::READ;
        $groupId = isset($this->post['group_id']) && $this->post['group_id'] !== ''
            ? (int) $this->post['group_id']
            : null;

        $userId = !empty($this->post['user_id']) ? (int) $this->post['user_id'] : null;
        if ($userId) {
            // Stored as "no access of its own" (see Auth\ApiKeyAuth): the rights are the user's.
            $code = isset($this->post['privilege']) || $groupId !== null
                ? 'invalid_for_user_key'
                : $this->checkKeyUser($userId);
            $privilege = \Auth\Authorization::ENTER;
        } else {
            $code = $this->checkAccess($privilege, $groupId);
        }
        $readOnly = filter_var($this->post['read_only'] ?? (bool) $userId, FILTER_VALIDATE_BOOLEAN);

        if ($code) {
            $this->returnJson(['status' => 'error', 'code' => $code]);
            return;
        }

        // Generate a cryptographically random 64-char hex key.
        $plainKey = bin2hex(random_bytes(32));
        $keyHash  = hash('sha256', $plainKey);

        $manage = new Manage($this->db);
        if (($userId || $readOnly) && !$manage->columnExists('bdus_api_keys', 'user_id')) {
            $this->returnJson(['status' => 'error', 'code' => 'error_saved']); // migration pending
            return;
        }
        $row    = [
            'key_hash'   => $keyHash,
            'label'      => $label,
            'created_by' => \Auth\CurrentUser::id(),
            'created_at' => time(),
            'privilege'  => $privilege,
        ];
        if ($groupId !== null) {
            $row['group_id'] = $groupId; // column added by M046
        }
        if ($userId) {
            $row['user_id'] = $userId; // columns added by M069
        }
        if ($readOnly) {
            $row['read_only'] = 1;
        }
        $id     = $manage->addRow('bdus_api_keys', $row);

        $this->returnJson([
            'status'    => 'success',
            'code'      => 'ok_api_key_created',
            'id'        => $id,
            'label'     => $label,
            'privilege' => $privilege,
            'group_id'  => $groupId,
            'user_id'   => $userId,
            'read_only' => $readOnly,
            'key'       => $plainKey, // shown ONCE — never stored in plain text
        ]);
    }

    /**
     * The rules for the access of a key, the same on creation and on edit.
     *
     * @return string|null  the error code, or null when the combination is acceptable
     */
    private function checkAccess(int $privilege, ?int $groupId): ?string
    {
        // 10 admin, 25 edit, 30 read, 39 enter: a key whose whole access comes from its group
        if (!in_array($privilege, [
            \Auth\Authorization::ADM, \Auth\Authorization::CREATE,
            \Auth\Authorization::READ, \Auth\Authorization::ENTER,
        ], true)) {
            return 'invalid_privilege';
        }
        // Optional group: its rules scope the key to tables and rows.
        if ($groupId !== null && !$this->groupExists($groupId)) {
            return 'group_not_found';
        }
        // A tier-39 key has no access of its own, so it needs a group...
        if ($privilege === \Auth\Authorization::ENTER && $groupId === null) {
            return 'group_required';
        }
        // ...and an admin key bypasses rules, so a group would mean nothing.
        if ($privilege === \Auth\Authorization::ADM && $groupId !== null) {
            return 'invalid_privilege';
        }
        return null;
    }

    /**
     * May the current principal give a key to user $userId (or change one they have)? Not for
     * someone who cannot enter the application, nor for someone more privileged than themselves:
     * what the key writes is signed with that user's name.
     *
     * @return string|null  the error code, or null
     */
    private function checkKeyUser(int $userId): ?string
    {
        $user = $this->db->query('SELECT privilege FROM bdus_users WHERE id = ?', [$userId], 'read')[0] ?? null;
        if (!$user || (int) $user['privilege'] > \Auth\Authorization::ENTER) {
            return 'user_not_found';
        }
        return (int) $user['privilege'] < (int) \Auth\CurrentUser::privilege() ? 'not_enough_privilege' : null;
    }

    /** The key row, or the error code to answer with (a revoked key is final: nothing changes it). */
    private function editableKey(): array|string
    {
        // the id of the route wins over one a body might carry
        $id = (int) ($this->get['id'] ?? ($this->request['id'] ?? 0));
        if (!$id) {
            return 'parameter_missing';
        }
        $row = $this->db->query('SELECT * FROM bdus_api_keys WHERE id = ?', [$id], 'read')[0] ?? null;
        if ($row === null) {
            return 'not_found';
        }
        return !empty($row['revoked_at']) ? 'api_key_revoked' : $row;
    }

    /**
     * PUT { label?, privilege?, group_id?, read_only? } — change a key without recreating it. Only what is
     * sent changes (group_id null or '' removes the group); the result must follow the rules of
     * creation. Takes effect on the key's next request: rights are read from the table each time.
     * A revoked key cannot be edited. A key that belongs to a user takes `label` and
     * `read_only` only, and the user cannot be changed (the history names the key).
     *
     * Response: { status: 'success', code: 'ok_api_key_updated', id, label, privilege, group_id, read_only }
     */
    public function editKey(): void
    {
        if (!\Auth\Authorization::can('admin')) {
            $this->returnJson(['status' => 'error', 'code' => 'not_enough_privilege']);
            return;
        }
        $key = $this->editableKey();
        if (is_string($key)) {
            $this->returnJson(['status' => 'error', 'code' => $key] + ($key === 'parameter_missing' ? ['detail' => 'id'] : []));
            return;
        }

        $label = $key['label'];
        if (array_key_exists('label', $this->post)) {
            $label = trim((string) $this->post['label']);
            if ($label === '') {
                $this->returnJson(['status' => 'error', 'code' => 'parameter_missing', 'detail' => 'label']);
                return;
            }
        }
        $privilege = array_key_exists('privilege', $this->post) ? (int) $this->post['privilege'] : (int) $key['privilege'];
        $groupId   = !empty($key['group_id']) ? (int) $key['group_id'] : null;
        if (array_key_exists('group_id', $this->post)) {
            $groupId = $this->post['group_id'] === null || $this->post['group_id'] === '' ? null : (int) $this->post['group_id'];
        }
        $userId = !empty($key['user_id']) ? (int) $key['user_id'] : null;
        if (array_key_exists('user_id', $this->post)) {
            $code = 'invalid_for_user_key';
        } elseif ($userId) {
            $code = array_key_exists('privilege', $this->post) || array_key_exists('group_id', $this->post)
                ? 'invalid_for_user_key'
                : $this->checkKeyUser($userId);
        } else {
            $code = $this->checkAccess($privilege, $groupId);
        }
        if ($code) {
            $this->returnJson(['status' => 'error', 'code' => $code]);
            return;
        }
        $readOnly = array_key_exists('read_only', $this->post)
            ? filter_var($this->post['read_only'], FILTER_VALIDATE_BOOLEAN)
            : !empty($key['read_only']);

        try {
            $this->db->query(
                'UPDATE bdus_api_keys SET label = ?, privilege = ?, group_id = ? WHERE id = ?',
                [$label, $privilege, $groupId, (int) $key['id']],
                'boolean'
            );
            if (array_key_exists('read_only', $this->post)) {
                $this->db->query(
                    'UPDATE bdus_api_keys SET read_only = ? WHERE id = ?',
                    [(int) $readOnly, (int) $key['id']],
                    'boolean'
                );
            }
        } catch (\Throwable $e) {
            $this->log?->error($e);
            $this->returnJson(['status' => 'error', 'code' => 'error_saved']);
            return;
        }
        $this->log?->info(sprintf(
            'API key #%d edited: level %d→%d, group %s→%s',
            $key['id'], (int) $key['privilege'], $privilege, $key['group_id'] ?: 'none', $groupId ?? 'none'
        ));

        $this->returnJson([
            'status' => 'success', 'code' => 'ok_api_key_updated',
            'id' => (int) $key['id'], 'label' => $label, 'privilege' => $privilege, 'group_id' => $groupId,
            'read_only' => $readOnly,
        ]);
    }

    /**
     * POST — switch a key off (disabled_at) until it is enabled again. Unlike revoking, this is
     * reversible; a revoked key stays revoked.
     *
     * Response: { status: 'success', code: 'ok_api_key_disabled' }
     */
    public function disableKey(): void
    {
        $this->setDisabled(true);
    }

    /** POST — switch a disabled key back on. Response: { status: 'success', code: 'ok_api_key_enabled' } */
    public function enableKey(): void
    {
        $this->setDisabled(false);
    }

    private function setDisabled(bool $disable): void
    {
        if (!\Auth\Authorization::can('admin')) {
            $this->returnJson(['status' => 'error', 'code' => 'not_enough_privilege']);
            return;
        }
        $key = $this->editableKey();
        if (is_string($key)) {
            $this->returnJson(['status' => 'error', 'code' => $key] + ($key === 'parameter_missing' ? ['detail' => 'id'] : []));
            return;
        }
        try {
            // an already disabled key keeps the time it was switched off
            $this->db->query(
                $disable
                    ? 'UPDATE bdus_api_keys SET disabled_at = ? WHERE id = ? AND disabled_at IS NULL'
                    : 'UPDATE bdus_api_keys SET disabled_at = NULL WHERE id = ?',
                $disable ? [time(), (int) $key['id']] : [(int) $key['id']],
                'boolean'
            );
        } catch (\Throwable $e) {
            // typically: M055 has not been applied yet
            $this->log?->error($e);
            $this->returnJson(['status' => 'error', 'code' => 'error_saved']);
            return;
        }
        $this->log?->info(sprintf('API key #%d %s', $key['id'], $disable ? 'disabled' : 'enabled'));
        $this->returnJson(['status' => 'success', 'code' => $disable ? 'ok_api_key_disabled' : 'ok_api_key_enabled']);
    }

    private function groupExists(int $id): bool
    {
        try {
            return !empty($this->db->query('SELECT id FROM bdus_groups WHERE id = ?', [$id], 'read'));
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * POST { id } — revoke an API key (sets revoked_at timestamp).
     *
     * Response: { status: 'success', code: 'ok_api_key_revoked' }
     */
    public function revokeKey(): void
    {
        if (!\Auth\Authorization::can('admin')) {
            $this->returnJson(['status' => 'error', 'code' => 'not_enough_privilege']);
            return;
        }

        $id = (int)($this->request['id'] ?? 0);
        if (!$id) {
            $this->returnJson([
                'status' => 'error',
                'code'   => 'parameter_missing',
                'detail' => 'id',
            ]);
            return;
        }

        $manage = new Manage($this->db);
        $manage->editRow('bdus_api_keys', $id, ['revoked_at' => time()]);

        $this->returnJson(['status' => 'success', 'code' => 'ok_api_key_revoked']);
    }

    /**
     * POST { id } — permanently delete an API key record. A key that appears in the
     * record history cannot be deleted (`api_key_has_history`): revoke it.
     *
     * Response: { status: 'success', code: 'ok_api_key_deleted' }
     */
    public function deleteKey(): void
    {
        if (!\Auth\Authorization::can('admin')) {
            $this->returnJson(['status' => 'error', 'code' => 'not_enough_privilege']);
            return;
        }

        $id = (int)($this->request['id'] ?? 0);
        if (!$id) {
            $this->returnJson([
                'status' => 'error',
                'code'   => 'parameter_missing',
                'detail' => 'id',
            ]);
            return;
        }

        $manage = new Manage($this->db);

        // The history names the author of a change after the key: a key that wrote
        // something can be revoked, not deleted.
        if ($manage->columnExists('bdus_versions', 'key_id')
            && $this->db->query('SELECT id FROM bdus_versions WHERE key_id = ? LIMIT 1', [$id], 'read')
        ) {
            $this->returnJson(['status' => 'error', 'code' => 'api_key_has_history']);
            return;
        }

        $manage->deleteRow('bdus_api_keys', $id);

        $this->returnJson(['status' => 'success', 'code' => 'ok_api_key_deleted']);
    }
}
