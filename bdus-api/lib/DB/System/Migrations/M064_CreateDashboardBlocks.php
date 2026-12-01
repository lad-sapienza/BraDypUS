<?php

/**
 * @copyright 2007-2026 Julian Bogdani
 * @license AGPL-3.0; see LICENSE
 */

namespace DB\System\Migrations;

use DB\System\Manage;

/**
 * Creates bdus_dashboard_blocks: the blocks of the home page, per project, per group and per user
 * (`Dashboard\Blocks`). The table starts empty: until an administrator edits the dashboard, the
 * default one is generated, so no data step is needed. Purely additive.
 *
 * The plan called the column `lock`; it is `lock_mode` because LOCK is a reserved word in MySQL.
 */
class M064_CreateDashboardBlocks
{
    public const NAME = 'M064_create_dashboard_blocks';

    public static function run(Manage $manage): void
    {
        $manage->createTable('bdus_dashboard_blocks');
    }
}
