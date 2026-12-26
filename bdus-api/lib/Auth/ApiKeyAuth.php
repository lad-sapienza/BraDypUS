<?php

/**
 * @copyright 2007-2025 Julian Bogdani
 * @license AGPL-3.0; see LICENSE
 *
 * API key authentication for the unified Bdus\Router surface.
 *
 * Clients pass a plain-text key in the `Authorization: Bearer {key}` header.
 * A `?api_key=` query-string parameter is NOT accepted: URLs end up in web
 * server, proxy and browser logs, and so would the key.
 *
 * On success, populates CurrentUser with the key's privilege level and sets
 * `is_api_key = true` so the rest of the stack can distinguish key auth from
 * JWT auth.  Plain-text keys are never stored; only SHA-256 hashes.
 *
 * A key may belong to a user (M069, `user_id`): level, groups and identity are
 * then the user's, read at every request. Signing the user out everywhere or
 * changing the password does not touch the key: the two are separate channels.
 */

namespace Auth;

use DB\DBInterface;

class ApiKeyAuth
{
    /**
     * Attempt to authenticate the current request via API key.
     *
     * Returns true and populates CurrentUser on success.
     * Returns false (silently) if no key is present or the key is invalid.
     *
     * @param DBInterface $db
     */
    public static function attempt(DBInterface $db): bool
    {
        $key = self::extractKey();
        if ($key === null) {
            return false;
        }

        $keyHash = hash('sha256', $key);

        // Newest shape first. `user_id`/`read_only` are added by M069, `disabled_at` by M055 and
        // `group_id` by M046: until a migration has run, keys keep working on what the table has. A table that does
        // not exist yet (migrations not run) means no key.
        // A key with a user is stored with level 39 and no group, so that a fallback to an
        // older shape can only give it less than it has, never more.
        $queries = [
            'SELECT id, label, privilege, group_id, user_id, read_only FROM bdus_api_keys WHERE key_hash = ? AND revoked_at IS NULL AND disabled_at IS NULL LIMIT 1',
            'SELECT id, label, privilege, group_id FROM bdus_api_keys WHERE key_hash = ? AND revoked_at IS NULL AND disabled_at IS NULL LIMIT 1',
            'SELECT id, label, privilege, group_id FROM bdus_api_keys WHERE key_hash = ? AND revoked_at IS NULL LIMIT 1',
            'SELECT id, label, privilege FROM bdus_api_keys WHERE key_hash = ? AND revoked_at IS NULL LIMIT 1',
        ];
        $rows = null;
        foreach ($queries as $sql) {
            try {
                $rows = $db->query($sql, [$keyHash], 'read');
                break;
            } catch (\Throwable $e) {
                // try the shape of the table before the next migration
            }
        }
        if ($rows === null) {
            return false;
        }

        if (empty($rows)) {
            return false;
        }

        $row = $rows[0];

        // Update last_used_at asynchronously (non-critical, fire-and-forget).
        try {
            $db->query(
                "UPDATE bdus_api_keys SET last_used_at = ? WHERE key_hash = ?",
                [time(), $keyHash],
                'boolean'
            );
        } catch (\Throwable $e) {
            // Intentionally ignored.
        }

        // Privilege: use stored value; fall back to READ (30) for legacy rows
        // that were created before M006 added the column.
        $privilege = isset($row['privilege']) && $row['privilege'] !== null
            ? (int) $row['privilege']
            : Authorization::READ;

        $principal = [
            'key_id'     => (int) $row['id'],
            'is_api_key' => true,
            'read_only'  => !empty($row['read_only']),
        ];

        if (!empty($row['user_id'])) {
            $user = self::keyUser($db, (int) $row['user_id']);
            if ($user === null) {
                return false;
            }
            CurrentUser::set($principal + $user);
            return true;
        }

        // Populate CurrentUser so all existing privilege checks work unchanged.
        // id=0 is intentional — a key without a user has no user identity.
        CurrentUser::set($principal + [
            'id'         => 0,
            'name'       => 'API Key: ' . ($row['label'] ?? 'unknown'),
            'privilege'  => $privilege,
            // Group whose rules scope this key (bdus_group_rules); null = tier only.
            'group_id'   => !empty($row['group_id']) ? (int) $row['group_id'] : null,
        ]);

        return true;
    }

    /**
     * The identity a key takes from its user, or null when the key must be refused: the user
     * is gone, waiting for approval, or cannot be read. A super admin's key acts as an admin:
     * no key reaches the super admin's operations.
     */
    private static function keyUser(DBInterface $db, int $userId): ?array
    {
        try {
            $user = $db->query('SELECT id, name, email, privilege FROM bdus_users WHERE id = ?', [$userId], 'read')[0] ?? null;
            $level = (int) ($user['privilege'] ?? 0);
            if (!$user || $level < Authorization::SUPERADM || $level > Authorization::ENTER) {
                return null;
            }
            $groups = $db->query('SELECT 1 AS x FROM bdus_user_groups WHERE user_id = ? LIMIT 1', [$userId], 'read');
        } catch (\Throwable $e) {
            return null;
        }

        return [
            'id'         => (int) $user['id'],
            'name'       => $user['name'],
            'email'      => $user['email'],
            'privilege'  => max($level, Authorization::ADM),
            'has_groups' => !empty($groups),
        ];
    }

    // ── Private helpers ───────────────────────────────────────────────────────

    private static function extractKey(): ?string
    {
        $auth = $_SERVER['HTTP_AUTHORIZATION']
             ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION']
             ?? '';

        if ($auth === '' && function_exists('getallheaders')) {
            $all  = getallheaders();
            $auth = $all['Authorization'] ?? $all['authorization'] ?? '';
        }

        if (preg_match('/^Bearer\s+(.+)$/i', $auth, $m)) {
            return trim($m[1]);
        }

        return null;
    }

    /** Did the request present a credential (a Bearer token) at all? */
    public static function hasCredential(): bool
    {
        return self::extractKey() !== null;
    }
}
