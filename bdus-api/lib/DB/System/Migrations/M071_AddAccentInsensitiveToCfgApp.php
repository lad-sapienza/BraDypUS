<?php

/**
 * @copyright 2007-2026 Julian Bogdani
 * @license AGPL-3.0; see LICENSE
 */

namespace DB\System\Migrations;

use DB\System\Manage;

/**
 * Adds `accent_insensitive` to bdus_cfg_app: text searches of the application
 * ignore accents (see SQL\Fold). It replaces the instance-wide variable
 * BRADYPUS_ACCENT_INSENSITIVE, whose value is copied here so that searches
 * behave as before.
 *
 * Purely additive.
 */
class M071_AddAccentInsensitiveToCfgApp
{
    public const NAME = 'M071_add_accent_insensitive_to_cfg_app';

    public static function run(Manage $manage): void
    {
        if (!$manage->tableExists('bdus_cfg_app') || $manage->columnExists('bdus_cfg_app', 'accent_insensitive')) {
            return;
        }
        $db = $manage->getDb();
        $db->exec('ALTER TABLE bdus_cfg_app ADD COLUMN accent_insensitive INTEGER DEFAULT 0');
        if (\SQL\Fold::legacyEnv()) {
            $db->exec('UPDATE bdus_cfg_app SET accent_insensitive = 1');
        }
    }
}
