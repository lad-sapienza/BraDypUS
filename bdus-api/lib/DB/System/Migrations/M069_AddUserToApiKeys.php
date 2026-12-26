<?php

/**
 * @copyright 2007-2026 Julian Bogdani
 * @license AGPL-3.0; see LICENSE
 */

namespace DB\System\Migrations;

use DB\System\Manage;

/**
 * An API key can belong to a user (`user_id`): it then has the rights, groups and
 * identity of that user, read at every request, and its own level and group are
 * not used. `read_only` takes every write away from a key. Nullable and default 0:
 * existing keys are unchanged. Purely additive.
 */
class M069_AddUserToApiKeys
{
    public const NAME = 'M069_add_user_to_api_keys';

    public static function run(Manage $manage): void
    {
        if (!$manage->tableExists('bdus_api_keys')) {
            return;
        }
        if (!$manage->columnExists('bdus_api_keys', 'user_id')) {
            $manage->getDb()->exec('ALTER TABLE bdus_api_keys ADD COLUMN user_id INTEGER');
        }
        if (!$manage->columnExists('bdus_api_keys', 'read_only')) {
            $manage->getDb()->exec('ALTER TABLE bdus_api_keys ADD COLUMN read_only INTEGER DEFAULT 0');
        }
    }
}
