<?php

/**
 * @copyright 2007-2026 Julian Bogdani
 * @license AGPL-3.0; see LICENSE
 */

namespace DB\System\Migrations;

use DB\System\Manage;

/**
 * Makes the `creator` field of every table a `user` field (the id is stored, the name is shown).
 *
 * Only the `type` of the field changes: nothing else of its configuration and none of the data.
 * Only fields whose database type is INTEGER are touched, and the system tables (`bdus_*`, whose
 * `creator` is not a user id) are left alone. Fields already of type `user` are skipped, so it is
 * idempotent.
 */
class M067_CreatorFieldsAsUser
{
    public const NAME = 'M067_creator_fields_as_user';

    public static function run(Manage $manage): void
    {
        if (!$manage->tableExists('bdus_cfg_fields')) {
            return;
        }
        $db   = $manage->getDb();
        $rows = $db->query(
            "SELECT id, table_name, type, db_type FROM bdus_cfg_fields WHERE name = 'creator'",
            [],
            'read'
        ) ?: [];

        foreach ($rows as $row) {
            if (str_starts_with((string) $row['table_name'], 'bdus_')
                || ($row['type'] ?? null) === 'user'
                || strtoupper((string) ($row['db_type'] ?? '')) !== 'INTEGER') {
                continue;
            }
            $db->query('UPDATE bdus_cfg_fields SET type = ? WHERE id = ?', ['user', (int) $row['id']], 'boolean');
        }
    }
}
