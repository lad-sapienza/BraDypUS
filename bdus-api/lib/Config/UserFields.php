<?php

/**
 * @copyright 2007-2026 Julian Bogdani
 * @license AGPL-3.0; see LICENSE
 */

namespace Config;

/**
 * Fields whose integer value is the id of a user: the stored value is the id, what people see is
 * the name. These are the fields of type `user` and, without any configuration, the system fields
 * `creator` and `updated_by` (see AutoFields).
 */
final class UserFields
{
    public const TYPE = 'user';

    /** The group a `user` field is limited to (its id), or null for any user. */
    public static function group(array $fld): ?int
    {
        $g = $fld['user_group'] ?? null;
        return is_numeric($g) && (int) $g > 0 ? (int) $g : null;
    }

    /** @return string[] names of the user fields of $tb */
    public static function forTable(Config $cfg, string $tb): array
    {
        $out = [];
        foreach ($cfg->get("tables.{$tb}.fields") ?: [] as $name => $fld) {
            if (!is_array($fld)) {
                continue;
            }
            if (($fld['type'] ?? null) === self::TYPE
                || in_array(AutoFields::kind($fld), ['creator', 'updated_by'], true)) {
                $out[] = (string) ($fld['name'] ?? $name);
            }
        }
        return $out;
    }
}
