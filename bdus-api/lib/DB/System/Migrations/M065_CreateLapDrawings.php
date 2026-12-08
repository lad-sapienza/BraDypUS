<?php

/**
 * @copyright 2007-2026 Julian Bogdani
 * @license AGPL-3.0; see LICENSE
 */

namespace DB\System\Migrations;

use DB\System\Manage;

/**
 * Creates bdus_lap_drawings: the original data of every imported LAP drawing, attached to a record
 * or waiting for one (`Lap\Importer`). Purely additive.
 */
class M065_CreateLapDrawings
{
    public const NAME = 'M065_create_lap_drawings';

    public static function run(Manage $manage): void
    {
        $manage->createTable('bdus_lap_drawings');
    }
}
