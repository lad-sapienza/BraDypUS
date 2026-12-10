<?php

/**
 * @copyright 2007-2026 Julian Bogdani
 * @license AGPL-3.0; see LICENSE
 */

namespace DB\System\Migrations;

use DB\System\Manage;

/**
 * Creates bdus_db_actions (database functions registered as actions, `DbAction\Registry`) and
 * bdus_db_action_log (who ran which action, on how many records). Both start empty. Purely
 * additive.
 */
class M066_CreateDbActions
{
    public const NAME = 'M066_create_db_actions';

    public static function run(Manage $manage): void
    {
        $manage->createTable('bdus_db_actions');
        $manage->createTable('bdus_db_action_log');
    }
}
