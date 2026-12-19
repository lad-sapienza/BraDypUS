<?php

/**
 * @copyright 2007-2026 Julian Bogdani
 * @license AGPL-3.0; see LICENSE
 */

namespace DB\System\Migrations;

use DB\System\Manage;

/**
 * Adds bdus_lap_drawings.superseded_by: the uid of the drawing that replaces this one when the same
 * piece was drawn again (`Lap\Redraws`). Nullable: every existing drawing stays current. Purely additive.
 */
class M068_LapSupersededBy
{
    public const NAME = 'M068_lap_superseded_by';

    public static function run(Manage $manage): void
    {
        if ($manage->tableExists('bdus_lap_drawings') && !$manage->columnExists('bdus_lap_drawings', 'superseded_by')) {
            $manage->getDb()->exec('ALTER TABLE bdus_lap_drawings ADD COLUMN superseded_by VARCHAR(64)');
        }
    }
}
