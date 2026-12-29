<?php

/**
 * @copyright 2007-2026 Julian Bogdani
 * @license AGPL-3.0; see LICENSE
 */

namespace DB\System\Migrations;

use DB\System\Manage;

/**
 * Adds `cors_origins` to bdus_cfg_app: the origins, space-separated, whose pages
 * may call the application from a browser (see Http\Cors). Empty by default.
 * It replaces the instance-wide variable BRADYPUS_CORS_ORIGIN, which is not
 * read any more and whose value is deliberately not copied.
 *
 * Purely additive.
 */
class M070_AddCorsOriginsToCfgApp
{
    public const NAME = 'M070_add_cors_origins_to_cfg_app';

    public static function run(Manage $manage): void
    {
        if ($manage->tableExists('bdus_cfg_app') && !$manage->columnExists('bdus_cfg_app', 'cors_origins')) {
            $manage->getDb()->exec('ALTER TABLE bdus_cfg_app ADD COLUMN cors_origins TEXT');
        }
    }
}
