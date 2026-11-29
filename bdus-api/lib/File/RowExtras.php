<?php

namespace File;

use Auth\FileAccess;
use DB\DBInterface;

/**
 * What a row of the files table needs beyond its columns when it is listed by the generic
 * record list (#91): the cards view and the details drawer work from the list itself.
 *
 *  - `uuid`, `ext`, `public`  always present (they are not always among the shown columns)
 *  - `is_image`               from the extension
 *  - `links`                  `[{ tb, record_id }]`, only to records the principal may read
 *  - `can_update`, `can_delete`  per file: "every linked record is changeable" is not SQL, so
 *                             it stays in PHP (Auth\FileAccess::mayChange)
 *
 * A value the list already carries (a shown column) is never overwritten.
 */
final class RowExtras
{
    public const IMAGE_EXTS = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'avif', 'bmp', 'ico', 'tif', 'tiff', 'svg'];

    /**
     * @param  array<int, array<string, mixed>> $rows rows of the generic list (each with an `id`)
     * @return array<int, array<string, mixed>>
     */
    public static function apply(DBInterface $db, FileAccess $access, array $rows): array
    {
        $idOf = static fn(array $r): int => (int) (is_array($r['id'] ?? null) ? ($r['id']['val'] ?? 0) : ($r['id'] ?? 0));
        $ids  = array_values(array_filter(array_map($idOf, $rows)));
        if (!$ids) {
            return $rows;
        }

        $in    = implode(',', array_fill(0, count($ids), '?'));
        $cols  = [];
        foreach ($db->query("SELECT id, uuid, ext, public FROM bdus_files WHERE id IN ({$in})", $ids, 'read') ?: [] as $c) {
            $cols[(int) $c['id']] = $c;
        }

        $linkRows = $access->readableLinks(
            $db->query("SELECT file_id, table_name, record_id FROM bdus_file_links WHERE file_id IN ({$in})", $ids, 'read') ?: []
        );
        $links = [];
        foreach ($linkRows as $l) {
            $links[(int) $l['file_id']][] = ['tb' => $l['table_name'], 'record_id' => (int) $l['record_id']];
        }

        foreach ($rows as &$r) {
            $id = $idOf($r);
            $c  = $cols[$id] ?? null;
            if (!$c) {
                continue;
            }
            $ext = (string) ($c['ext'] ?? '');
            $r['uuid']       ??= $c['uuid'];
            $r['ext']        ??= $ext;
            $r['public']     ??= $c['public'] === null ? null : (bool) $c['public'];
            $r['is_image']     = in_array(strtolower($ext), self::IMAGE_EXTS, true);
            $r['links']        = $links[$id] ?? [];
            $r['can_update']   = $access->mayChange('update', $id);
            $r['can_delete']   = $access->mayChange('delete', $id);
        }
        unset($r);

        return $rows;
    }
}
