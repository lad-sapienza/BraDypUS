<?php

/**
 * @copyright 2007-2026 Julian Bogdani
 * @license AGPL-3.0; see LICENSE
 */

declare(strict_types=1);

namespace Lap;

use Config\Config;
use DB\Alter;
use DB\DBInterface;
use DB\Inspect;

/**
 * The LAP plugin of a table: the `{tb}_lap` plugin table (one row per drawing attached to a record)
 * and the settings, kept in the `lap` attribute of the table itself:
 * `match_field`, `suffix` (Suffix), `replace_by_id` (Redraws) and `style` (Style) when the drawings are not shown with the defaults.
 */
final class Plugin
{
    public const SUFFIX = '_lap';

    /** column => [label, DB type] */
    public const COLUMNS = [
        'lap_id'        => ['LAP id',             'VARCHAR(255)'],
        'source'        => ['Source',             'VARCHAR(255)'],
        'radius'        => ['Radius (mm)',        'FLOAT'],
        'diameter'      => ['Diameter (mm)',      'FLOAT'],
        'rim'           => ['Rim',                'INTEGER'],
        'bottom'        => ['Bottom',             'INTEGER'],
        'lid'           => ['Lid',                'INTEGER'],
        'eve'           => ['EVE',                'FLOAT'],
        'date_created'  => ['Drawn on',           'VARCHAR(40)'],
        'date_modified' => ['Drawing changed on', 'VARCHAR(40)'],
        'sw_version'    => ['LAP version',        'VARCHAR(20)'],
        'lap_uid'       => ['LAP identifier',     'VARCHAR(64)'],
    ];

    /** @return array{match_field: string, suffix?: string}|null */
    public static function settings(Config $cfg, string $tb): ?array
    {
        $lap = $cfg->get("tables.{$tb}.lap");

        return is_array($lap) && !empty($lap['match_field']) ? $lap : null;
    }

    /**
     * Validated settings from a request.
     *
     * @throws LapException
     */
    public static function validate(Config $cfg, string $tb, array $in): array
    {
        $fields = array_column($cfg->get("tables.{$tb}.fields") ?: [], 'name');
        $match  = $in['match_field'] ?? '';
        if (!is_string($match) || !in_array($match, $fields, true)) {
            throw new LapException('lap_match_field_invalid');
        }
        $settings = [
            'match_field' => $match,
            'suffix'      => Suffix::check($in['suffix'] ?? self::settings($cfg, $tb)['suffix'] ?? Suffix::DEFAULT),
        ];
        // A drawing made again with the same id replaces the earlier one. Off unless asked for; kept only when on.
        $replace = $in['replace_by_id'] ?? self::settings($cfg, $tb)['replace_by_id'] ?? false;
        if (filter_var($replace, FILTER_VALIDATE_BOOLEAN)) {
            $settings['replace_by_id'] = true;
        }
        // Saving these settings again does not touch the style, which has its own page.
        $style = self::settings($cfg, $tb)['style'] ?? null;

        return $style ? $settings + ['style' => $style] : $settings;
    }

    /**
     * How many values of the match field end like the suffix: with such a form, a value can be taken
     * for a drawing of another object (`2026_12` read with `_{n}`). Worth a warning.
     */
    public static function resembling(DBInterface $db, string $tb, array $settings): int
    {
        $suffix = Suffix::of($settings);
        $n = 0;
        foreach ($db->query("SELECT {$settings['match_field']} AS v FROM {$tb}", [], 'read') ?: [] as $row) {
            $n += $suffix->split(trim((string) $row['v']))[1] === null ? 0 : 1;
        }
        return $n;
    }

    /**
     * @param array $style as sent; only what differs from the defaults is kept
     * @return array what was stored
     * @throws LapException
     */
    public static function saveStyle(DBInterface $db, Config $cfg, string $tb, array $style): array
    {
        $settings = self::settings($cfg, $tb) ?? throw new LapException('lap_not_active');
        $custom = Style::custom($style);
        unset($settings['style']);
        self::storeSettings($db, $tb, $custom ? $settings + ['style' => $custom] : $settings);

        return $custom;
    }

    /**
     * The plugin table of `$tb`. The name is stored with the settings, because renaming the parent
     * table does not rename its plugin table.
     */
    public static function tableName(Config $cfg, string $tb): string
    {
        return self::settings($cfg, $tb)['table'] ?? $tb . self::SUFFIX;
    }

    /** Creates what is missing and stores the settings. Safe to repeat. */
    public static function activate(DBInterface $db, Config $cfg, string $tb, array $settings): void
    {
        $plugin  = self::tableName($cfg, $tb);
        $inspect = new Inspect($db);
        $alter   = new Alter($db);

        $alter->createMinimalTable($plugin, true, $tb);

        $existing = array_column($inspect->tableColumns($plugin), 'fld');
        foreach (self::COLUMNS as $col => [, $type]) {
            if (!in_array($col, $existing, true)) {
                $alter->addFld($plugin, $col, $type);
            }
        }

        // Config\LoadFromDB derives tables.{tb}.plugin[] from this relation.
        if (!$db->query("SELECT 1 FROM bdus_cfg_relations WHERE from_tb = ? AND from_col = 'id_link'", [$plugin], 'read')) {
            $db->query(
                'INSERT INTO bdus_cfg_relations (from_tb, from_col, to_tb, to_col, on_delete, on_update)
                 VALUES (?, ?, ?, ?, ?, ?)',
                [$plugin, 'id_link', $tb, 'id', 'RESTRICT', 'CASCADE'],
                'boolean'
            );
        }

        $cfg->setTable([
            'name'      => $plugin,
            'label'     => 'LAP',
            'is_plugin' => 1,
            'plugin_of' => $tb,
            'order'     => 'id',
            'id_field'  => 'id',
            'preview'   => ['lap_id'],
        ]);
        $cfg->setFld($plugin, 'id', ['name' => 'id', 'label' => 'Id', 'type' => 'text', 'readonly' => true, 'db_type' => 'INTEGER']);
        $cfg->setFld($plugin, 'id_link', ['name' => 'id_link', 'label' => 'Linked id', 'type' => 'text', 'db_type' => 'INTEGER', 'hide' => true]);
        foreach (self::COLUMNS as $col => [$label, $type]) {
            $cfg->setFld($plugin, $col, [
                'name' => $col, 'label' => $label, 'type' => 'text', 'db_type' => $type, 'readonly' => true,
            ] + ($col === 'lap_uid' ? ['hide' => true] : []));
        }

        self::storeSettings($db, $tb, $settings + ['table' => $plugin]);
    }

    /** Detaches the plugin: the table and its data stay, activating again shows them. */
    public static function deactivate(DBInterface $db, Config $cfg, string $tb): void
    {
        $db->query(
            "DELETE FROM bdus_cfg_relations WHERE from_tb = ? AND from_col = 'id_link'",
            [self::tableName($cfg, $tb)],
            'boolean'
        );
        self::storeSettings($db, $tb, null);
    }

    private static function storeSettings(DBInterface $db, string $tb, ?array $settings): void
    {
        $rows  = $db->query('SELECT extra FROM bdus_cfg_tables WHERE name = ?', [$tb], 'read');
        $extra = json_decode((string) ($rows[0]['extra'] ?? ''), true);
        $extra = is_array($extra) ? $extra : [];
        if ($settings === null) {
            unset($extra['lap']);
        } else {
            $extra['lap'] = $settings;
        }
        $db->query(
            'UPDATE bdus_cfg_tables SET extra = ? WHERE name = ?',
            [$extra ? json_encode($extra, JSON_UNESCAPED_UNICODE) : null, $tb],
            'boolean'
        );
    }
}
