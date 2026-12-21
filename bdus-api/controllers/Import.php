<?php

namespace Bdus\Controllers;

use Geo\WktGeoJson;
use Upload\JsonStream;
use Upload\Temp;
use Upload\UploadException;

/**
 * @copyright 2007-2025 Julian Bogdani
 * @license AGPL-3.0; see LICENSE
 *
 * Import module — batch-import CSV, JSON, GeoJSON and photo ZIPs.
 *
 * Two-step workflow (avoids double upload):
 *   Step 1 — previewFile() / previewPhotos()
 *             Uploads file(s) to a server-side temp location, returns
 *             a temp_id plus preview data (columns, rows, geo props, …).
 *             A large file is first sent in pieces to POST /api/upload.
 *   Step 2 — importData() / importGeoJson() / importPhotos()
 *             Receives temp_id, runs the atomic import and cleans up.
 *
 * Additional utility:
 *   getTableFields() — returns field list for a given table (used by the
 *                      Vue mapping UI to populate dropdowns).
 *
 * All mutating endpoints require edit privilege.
 * getTableFields() requires read privilege.
 */

class Import extends \Bdus\Controller
{
    // ── Utility ───────────────────────────────────────────────────────────────

    /**
     * GET ?tb=<table>
     * Returns the list of fields for a table (name, label, type).
     * Used by the Vue mapping step to populate column → field dropdowns.
     *
     * Response: { status: 'success', fields: [{name, label, type}, …] }
     */
    public function getTableFields(): void
    {
        $tb = $this->get['tb'] ?? null;

        if (!\Auth\Authorization::can('read', table: $tb)) {
            $this->returnJson(['status' => 'error', 'code' => 'not_enough_privilege']);
            return;
        }

        if (!$tb) {
            $this->returnJson(['status' => 'error', 'code' => 'parameter_missing', 'detail' => 'tb']);
            return;
        }

        $fields = $this->cfg->get("tables.{$tb}.fields") ?: [];
        $result = array_values(array_map(fn(array $f): array => [
            'name'  => $f['name'],
            'label' => $f['label'] ?? $f['name'],
            'type'  => $f['type']  ?? 'text',
        ], $fields));

        $this->returnJson(['status' => 'success', 'fields' => $result]);
    }

    // ── Step 1: upload + preview ──────────────────────────────────────────────

    /**
     * POST multipart: file, type (csv|json|geojson), [tb] (required for geojson)
     *
     * CSV/JSON response:
     *   { status, temp_id, columns: string[], rows: any[][], count: int }
     *
     * GeoJSON response:
     *   { status, temp_id, count, geometry_types: string[],
     *     geo_props: string[], geo_field: string|null }
     */
    public function previewFile(): void
    {
        if (!\Auth\Authorization::canOnSomeTable('edit') && !\Auth\Authorization::canOnSomeTable('add_new')) {
            $this->returnJson(['status' => 'error', 'code' => 'not_enough_privilege']);
            return;
        }

        $type     = $this->post['type']      ?? null;
        $uploadId = $this->post['upload_id'] ?? null;
        $file     = $_FILES['file']          ?? null;

        if (!$type || (!$uploadId && (!$file || $file['error'] !== UPLOAD_ERR_OK))) {
            $this->returnJson(['status' => 'error', 'code' => 'import_error_no_file']);
            return;
        }

        set_time_limit(0);
        $temp   = Temp::forCurrentUser();
        $tempId = Temp::newId();
        try {
            $tempPath = $uploadId ? $temp->claim($uploadId, $tempId, 'data') : $temp->adopt($file, $tempId, 'data');
        } catch (UploadException $e) {
            $this->returnJson(['status' => 'error', 'code' => $e->getMessage()]);
            return;
        }

        try {
            if ($type === 'csv') {
                [$columns, $rows, $count] = $this->previewCsvFile($tempPath);
                $this->returnJson([
                    'status'  => 'success',
                    'temp_id' => $tempId,
                    'columns' => $columns,
                    'rows'    => $rows,
                    'count'   => $count,
                ]);

            } elseif ($type === 'json') {
                [$columns, $rows, $count] = $this->previewJsonFile($tempPath);
                $this->returnJson([
                    'status'  => 'success',
                    'temp_id' => $tempId,
                    'columns' => $columns,
                    'rows'    => $rows,
                    'count'   => $count,
                ]);

            } elseif ($type === 'geojson') {
                [$count, $geoTypes, $geoProps] = $this->previewGeoJsonFile($tempPath);
                $this->returnJson([
                    'status'         => 'success',
                    'temp_id'        => $tempId,
                    'count'          => $count,
                    'geometry_types' => $geoTypes,
                    'geo_props'      => $geoProps,
                    // Null when the table has no geodata: the interface does not let go on.
                    'geo_field'      => !empty($this->post['tb']) && $this->cfg->get("tables.{$this->post['tb']}.geodata")
                        ? 'geodata'
                        : null,
                ]);

            } else {
                @unlink($tempPath);
                $this->returnJson(['status' => 'error', 'code' => 'import_error_unknown_type']);
            }

        } catch (\Throwable $e) {
            @unlink($tempPath);
            $this->log->error($e);
            $this->returnJson([
                'status' => 'error',
                'code'   => 'import_error_parse',
                'detail' => $e->getMessage(),
            ]);
        }
    }

    /**
     * POST multipart: zip, index (CSV with filename,record_id columns), tb
     * or JSON: { zip_upload_id, index_upload_id, tb } — files sent to POST /api/upload
     *
     * Response:
     *   { status, temp_id, index_rows: [{filename,record_id}…],
     *     missing_files: string[], total: int }
     */
    public function previewPhotos(): void
    {
        if (!\Auth\Authorization::canOnSomeTable('edit') && !\Auth\Authorization::canOnSomeTable('add_new')) {
            $this->returnJson(['status' => 'error', 'code' => 'not_enough_privilege']);
            return;
        }

        $given = [];
        foreach (['zip', 'index'] as $name) {
            $uploadId = $this->post[$name . '_upload_id'] ?? null;
            $file     = $_FILES[$name] ?? null;
            if (!$uploadId && (!$file || $file['error'] !== UPLOAD_ERR_OK)) {
                $this->returnJson(['status' => 'error', 'code' => 'import_error_no_file']);
                return;
            }
            $given[$name] = [$uploadId, $file];
        }

        set_time_limit(0);
        $temp   = Temp::forCurrentUser();
        $tempId = Temp::newId();
        try {
            $paths = [];
            foreach (['zip' => 'zip', 'index' => 'csv'] as $name => $kind) {
                [$uploadId, $file] = $given[$name];
                $paths[$kind] = $uploadId ? $temp->claim($uploadId, $tempId, $kind) : $temp->adopt($file, $tempId, $kind);
            }
        } catch (UploadException $e) {
            $this->returnJson(['status' => 'error', 'code' => $e->getMessage()]);
            return;
        }
        ['zip' => $zipPath, 'csv' => $idxPath] = $paths;

        try {
            $index = $this->parseCsvIndex($idxPath);

            // Collect filenames present in the ZIP
            $zip = new \ZipArchive();
            if ($zip->open($zipPath) !== true) {
                throw new \RuntimeException('import_error_zip');
            }
            $zipFiles = [];
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $zipFiles[basename($zip->getNameIndex($i))] = true;
            }
            $zip->close();

            $missing = [];
            foreach ($index as $row) {
                if ($row['filename'] && !isset($zipFiles[$row['filename']])) {
                    $missing[] = $row['filename'];
                }
            }

            $this->returnJson([
                'status'        => 'success',
                'temp_id'       => $tempId,
                'index_rows'    => array_slice($index, 0, 10),
                'missing_files' => $missing,
                'total'         => count($index),
            ]);

        } catch (\Throwable $e) {
            $this->log->error($e);
            $this->returnJson([
                'status' => 'error',
                'code'   => $e->getMessage() ?: 'import_error_file',
            ]);
        }
    }

    // ── Step 2: run import ────────────────────────────────────────────────────

    /**
     * POST JSON: { temp_id, type (csv|json), tb, mapping: {fileCol: tableField},
     *              key_field }
     *
     * Upserts all rows inside a single transaction.
     * On any error the transaction is rolled back and the error row is reported.
     *
     * Response: { status, code, inserted, updated, total }
     */
    public function importData(): void
    {
        $tempId   = $this->post['temp_id']   ?? null;
        $type     = $this->post['type']      ?? 'csv';
        $tb       = $this->post['tb']        ?? null;
        $mapping  = $this->post['mapping']   ?? [];   // {fileCol: tableField}
        $keyField = $this->post['key_field'] ?? null; // table field used as upsert key

        // Table-level gate only: each existing record is then judged by mayChange() (a self writer: own
        // records), each new one by the create right.
        if (!\Auth\Authorization::can('edit', table: $tb) && !\Auth\Authorization::can('add_new', table: $tb)) {
            $this->returnJson(['status' => 'error', 'code' => 'not_enough_privilege']);
            return;
        }

        if (!$tempId || !$tb || !$keyField || empty($mapping)) {
            $this->returnJson(['status' => 'error', 'code' => 'parameter_missing']);
            return;
        }

        set_time_limit(0);
        $tempPath = Temp::forCurrentUser()->path($tempId, 'data');
        if ($tempPath === null) {
            $this->returnJson(['status' => 'error', 'code' => 'import_error_no_file']);
            return;
        }

        try {
            $rows = $this->iterateImportRows($tempPath, $type === 'json' ? 'json' : 'csv');
            // Peek at the first row now (a generator runs lazily) so an unreadable file is
            // refused here, before anything is written.
            $firstRow = null;
            foreach ($rows as $firstRow) {
                break;
            }
            if ($firstRow === null) {
                $rows = [];   // no data rows: an exhausted generator cannot be walked again
            }
        } catch (\Throwable $e) {
            @unlink($tempPath);
            $this->returnJson(['status' => 'error', 'code' => 'import_error_parse', 'detail' => $e->getMessage()]);
            return;
        }

        // Verify the key_field is covered by the mapping
        $keyFileCol = array_search($keyField, $mapping, true);
        if ($keyFileCol === false) {
            @unlink($tempPath);
            $this->returnJson(['status' => 'error', 'code' => 'import_error_no_key']);
            return;
        }

        // Validate that all mapping VALUES are known fields of the target table.
        // This catches typos or tampered requests before hitting the DB.
        $knownFields = array_column($this->cfg->get("tables.{$tb}.fields") ?: [], 'name');
        $unknownFields = [];
        foreach ($mapping as $tableField) {
            if ($tableField && !in_array($tableField, $knownFields, true)) {
                $unknownFields[] = $tableField;
            }
        }
        if ($unknownFields) {
            @unlink($tempPath);
            $this->returnJson([
                'status' => 'error',
                'code'   => 'import_error_invalid_field',
                'detail' => 'Unknown field(s) in mapping: ' . implode(', ', $unknownFields),
            ]);
            return;
        }

        // Validate that at least one mapping KEY exists in the parsed file columns.
        // If none match, every row would be silently skipped — tell the user instead.
        if (is_array($firstRow)) {
            $fileColumns = array_keys($firstRow);
            $matched = array_intersect(array_keys($mapping), $fileColumns);
            if (empty($matched)) {
                @unlink($tempPath);
                $this->returnJson([
                    'status' => 'error',
                    'code'   => 'import_error_mapping_mismatch',
                    'detail' => 'None of the mapped columns (' . implode(', ', array_keys($mapping)) . ')'
                            . ' were found in the file (' . implode(', ', $fileColumns) . ')',
                ]);
                return;
            }
        }

        $inserted = 0;
        $updated  = 0;

        try {
            $this->db->beginTransaction();

            // A generator that was peeked at (first row) carries on from that row, no re-read.
            foreach ($rows as $row) {
                $keyValue = $row[$keyFileCol] ?? null;
                if ($keyValue === null || $keyValue === '') continue;

                // Build mapped data (skip columns mapped to nothing)
                $data = [];
                foreach ($mapping as $fileCol => $tableField) {
                    if ($tableField && array_key_exists($fileCol, $row)) {
                        $data[$tableField] = $row[$fileCol];
                    }
                }
                if (empty($data)) continue;

                // An empty cell in a numeric/boolean/date column means NULL (PostgreSQL refuses '').
                foreach ($data as $f => $v) {
                    $data[$f] = \Record\ColumnValue::forColumn($this->cfg, $tb, (string) $f, $v, $this->db);
                }

                $existing = $this->db->query(
                    "SELECT id FROM {$tb} WHERE {$keyField} = ?",
                    [$keyValue],
                    'read'
                );

                if ($existing) {
                    $id = $existing[0]['id'];
                    // Updating an existing record: it must be inside the principal's scope and not frozen.
                    // Any refusal cancels the whole import (the transaction is rolled back below).
                    if (!$this->mayChange('update', $tb, (int) $id)) {
                        throw new \DomainException('not_enough_privilege');
                    }
                    $updateData = $data;
                    unset($updateData[$keyField]); // never overwrite the match key
                    if (empty($updateData)) { $updated++; continue; }

                    // Group rules may pin the value of some fields (#51).
                    $updateData = $this->access()->enforceValues('update', $tb, $updateData, (int) $id);
                    if ($updateData === null) {
                        throw new \DomainException('value_not_allowed');
                    }

                    $sets = implode(', ', array_map(fn($f) => "{$f} = ?", array_keys($updateData)));
                    $vals = array_values($updateData);
                    $vals[] = $id;
                    $this->db->query("UPDATE {$tb} SET {$sets} WHERE id = ?", $vals, 'boolean');
                    $updated++;
                } else {
                    if (!\Auth\Authorization::can('add_new', table: $tb)) {
                        throw new \DomainException('not_enough_privilege');
                    }
                    // Always set creator to the authenticated user. `creator`
                    // is a nullable FK to bdus_users(id) (ON DELETE SET NULL),
                    // never a plain integer — 0 is never a valid user id, so a
                    // falsy CurrentUser::id() (API key auth, no human identity
                    // by design — see issue #56) must map to null, not 0, or
                    // the INSERT violates the FK constraint.
                    $data['creator'] = \Auth\CurrentUser::id() ?: null;

                    // Group rules may pin the value of some fields (#51); an
                    // empty one is filled in when a single value is allowed.
                    $data = $this->access()->enforceValues('create', $tb, $data);
                    if ($data === null) {
                        throw new \DomainException('value_not_allowed');
                    }
                    $cols = implode(', ', array_keys($data));
                    $phs  = implode(', ', array_fill(0, count($data), '?'));
                    $this->db->query(
                        "INSERT INTO {$tb} ({$cols}) VALUES ({$phs})",
                        array_values($data),
                        'id'
                    );
                    $inserted++;
                }
            }

            $this->db->commit();
            @unlink($tempPath);

            $total = $inserted + $updated;
            $this->returnJson([
                'status'   => $total > 0 ? 'success' : 'warning',
                'code'     => 'ok_import_data',
                'inserted' => $inserted,
                'updated'  => $updated,
                'total'    => $total,
                'detail'   => $total > 0 ? null
                    : 'No rows were imported. Verify that the file contains data rows'
                    . ' and that the column mapping matches the file headers.',
            ]);

        } catch (\Throwable $e) {
            $this->db->rollBack();
            @unlink($tempPath);
            // A refusal, or a file found to be malformed half way: nothing was written.
            if ($e instanceof \DomainException || $e instanceof UploadException) {
                $this->returnJson(['status' => 'error', 'code' => $e->getMessage()]);
                return;
            }
            $this->log->error($e);
            $this->returnJson([
                'status' => 'error',
                'code'   => 'import_error_transaction',
                'detail' => $e->getMessage(),
            ]);
        }
    }

    /**
     * POST JSON: { temp_id, tb, geo_prop, key_field }
     *
     * For each GeoJSON feature:
     *   1. Look up record by feature.properties[geo_prop] == table.key_field
     *   2. Upsert geometry into bdus_geodata (table_link=tb, id_link=record.id)
     *
     * Geodata is stored in the bdus_geodata system table, not as a column in
     * the user table. Upsert: UPDATE if a row already exists, INSERT otherwise.
     *
     * Atomic — any error triggers rollback.
     *
     * Response: { status, code, updated, not_found, total }
     */
    public function importGeoJson(): void
    {
        $tempId   = $this->post['temp_id']   ?? null;
        $tb       = $this->post['tb']        ?? null;
        $geoProp  = $this->post['geo_prop']  ?? null; // GeoJSON property used as key
        $keyField = $this->post['key_field'] ?? null; // matching table field

        // Table-level gate only: each existing record is then judged by mayChange() (a self writer: own
        // records), each new one by the create right.
        if (!\Auth\Authorization::can('edit', table: $tb) && !\Auth\Authorization::can('add_new', table: $tb)) {
            $this->returnJson(['status' => 'error', 'code' => 'not_enough_privilege']);
            return;
        }

        if (!$tempId || !$tb || !$geoProp || !$keyField) {
            $this->returnJson(['status' => 'error', 'code' => 'parameter_missing']);
            return;
        }

        set_time_limit(0);
        $tempPath = Temp::forCurrentUser()->path($tempId, 'data');
        if ($tempPath === null) {
            $this->returnJson(['status' => 'error', 'code' => 'import_error_no_file']);
            return;
        }

        if (JsonStream::type($tempPath) !== 'FeatureCollection') {
            @unlink($tempPath);
            $this->returnJson(['status' => 'error', 'code' => 'import_error_parse']);
            return;
        }

        $total    = 0;
        $updated  = 0;
        $notFound = 0;

        try {
            $this->db->beginTransaction();

            foreach (JsonStream::features($tempPath) as $feature) {
                $total++;
                $keyValue = $feature['properties'][$geoProp] ?? null;
                if ($keyValue === null) { $notFound++; continue; }

                $existing = $this->db->query(
                    "SELECT id FROM {$tb} WHERE {$keyField} = ?",
                    [$keyValue],
                    'read'
                );
                if (!$existing) { $notFound++; continue; }

                $recordId = (int) $existing[0]['id'];

                // A geometry is part of its record; one refusal cancels the whole import.
                if (!$this->mayChange('update', $tb, $recordId)) {
                    throw new \DomainException('not_enough_privilege');
                }

                $wkt = WktGeoJson::toWkt($feature['geometry']);

                // Upsert into bdus_geodata
                $geoRow = $this->db->query(
                    "SELECT id FROM bdus_geodata WHERE table_link = ? AND id_link = ?",
                    [$tb, $recordId],
                    'read'
                );

                if ($geoRow) {
                    $this->db->query(
                        "UPDATE bdus_geodata SET geometry = ? WHERE id = ?",
                        [$wkt, (int) $geoRow[0]['id']],
                        'boolean'
                    );
                } else {
                    $this->db->query(
                        "INSERT INTO bdus_geodata (table_link, id_link, geometry) VALUES (?, ?, ?)",
                        [$tb, $recordId, $wkt],
                        'id'
                    );
                }
                $updated++;
            }

            $this->db->commit();
            @unlink($tempPath);

            $this->returnJson([
                'status'    => 'success',
                'code'      => 'ok_import_geojson',
                'updated'   => $updated,
                'not_found' => $notFound,
                'total'     => $total,
            ]);

        } catch (\Throwable $e) {
            $this->db->rollBack();
            @unlink($tempPath);
            // A refusal, or a file found to be malformed half way: nothing was written.
            if ($e instanceof \DomainException || $e instanceof UploadException) {
                $this->returnJson(['status' => 'error', 'code' => $e->getMessage()]);
                return;
            }
            $this->log->error($e);
            $this->returnJson([
                'status' => 'error',
                'code'   => 'import_error_transaction',
                'detail' => $e->getMessage(),
            ]);
        }
    }

    /**
     * POST JSON: { temp_id, tb }
     *
     * For each row in the index CSV:
     *   1. Locate photo in the ZIP by filename
     *   2. Copy to PROJ_DIR/files/ with a collision-safe name
     *   3. Insert into {prefix}files
     *   4. Insert into {prefix}file_links (table_name = tb, record_id)
     *
     * Atomic — any DB error triggers rollback (already-written files are left
     * in place but orphaned; a future cleanup pass can remove them).
     *
     * Response: { status, code, linked, not_found, total }
     */
    public function importPhotos(): void
    {
        $tempId = $this->post['temp_id'] ?? null;
        $tb     = $this->post['tb']      ?? null;

        // Table-level gate only: each existing record is then judged by mayChange() (a self writer: own
        // records), each new one by the create right.
        if (!\Auth\Authorization::can('edit', table: $tb) && !\Auth\Authorization::can('add_new', table: $tb)) {
            $this->returnJson(['status' => 'error', 'code' => 'not_enough_privilege']);
            return;
        }

        if (!$tempId || !$tb) {
            $this->returnJson(['status' => 'error', 'code' => 'parameter_missing']);
            return;
        }

        set_time_limit(0);
        $temp    = Temp::forCurrentUser();
        $zipPath = $temp->path($tempId, 'zip');
        $idxPath = $temp->path($tempId, 'csv');

        if ($zipPath === null || $idxPath === null) {
            $this->returnJson(['status' => 'error', 'code' => 'import_error_no_file']);
            return;
        }

        $filesDir = PROJ_DIR . 'files/';
        if (!is_dir($filesDir)) {
            @mkdir($filesDir, 0755, true);
        }

        $index  = $this->parseCsvIndex($idxPath);

        // Every target record must be open to this change before any file is
        // written: a refusal cancels the whole import and leaves nothing behind.
        foreach ($index as $row) {
            $targetId = isset($row['record_id']) ? (int) $row['record_id'] : 0;
            if ($targetId && !$this->mayChange('update', $tb, $targetId)) {
                $this->returnJson(['status' => 'error', 'code' => 'not_enough_privilege']);
                return;
            }
        }

        $zip = new \ZipArchive();
        if ($zip->open($zipPath) !== true) {
            $this->returnJson(['status' => 'error', 'code' => 'import_error_zip']);
            return;
        }

        $linked   = 0;
        $notFound = 0;

        // Where each file name is in the archive, read once: thousands of photos are looked up.
        $byName = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $byName[basename($zip->getNameIndex($i))] ??= $i;
        }

        try {
            $this->db->beginTransaction();

            foreach ($index as $row) {
                $filename = $row['filename'] ?? null;
                $recordId = isset($row['record_id']) ? (int) $row['record_id'] : null;

                if (!$filename || !$recordId) { $notFound++; continue; }

                // Locate file in ZIP (exact path first, then basename)
                $zipIdx = $zip->locateName($filename);
                if ($zipIdx === false) {
                    $zipIdx = $byName[$filename] ?? false;
                }
                if ($zipIdx === false) { $notFound++; continue; }

                // Verify the target record exists
                $rec = $this->db->query(
                    "SELECT id FROM {$tb} WHERE id = ?",
                    [$recordId],
                    'read'
                );
                if (!$rec) { $notFound++; continue; }

                // Insert into the system files table first: the row gets a random
                // uuid, which IS the physical filename ({uuid}.{ext}, same convention
                // as Record::uploadFile(), see File\Store). `filename` stores the clean
                // original basename as metadata only, never used to build a path.
                $ext      = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
                $baseName = pathinfo($filename, PATHINFO_FILENAME);

                try {
                    ['id' => $fileId, 'uuid' => $uuid] = \File\Store::create($this->db, 'import', $ext, $baseName);
                } catch (\InvalidArgumentException) {
                    $notFound++; // unusable extension: nothing was inserted
                    continue;
                }
                if (!$fileId) { $notFound++; continue; }

                $destPath = \File\Store::path(PROJ_DIR, $uuid, $ext);
                $in = $zip->getStreamIndex($zipIdx);
                if ($in === false || file_put_contents($destPath, $in) === false) {
                    throw new \RuntimeException('Cannot extract ' . $filename);
                }
                fclose($in);

                // Resize / convert format if configured — same as a normal
                // upload (Record::uploadFile()) — bulk-imported images were
                // previously never resized/converted at all.
                $processed = \Image\Resizer::process($destPath, [
                    'maxPx'   => (int) ($this->cfg->get('main.maxImageSize') ?? 0),
                    'convert' => (bool) ($this->cfg->get('main.imageConvert') ?? false),
                    'format'  => (string) ($this->cfg->get('main.imageFormat') ?? 'webp'),
                    'quality' => (int) ($this->cfg->get('main.imageQuality') ?? 85),
                    'dpi'     => (int) ($this->cfg->get('main.imageDpi') ?? 72),
                ]);
                if ($processed['ext'] !== $ext) {
                    $this->db->query("UPDATE bdus_files SET ext = ? WHERE id = ?", [$processed['ext'], $fileId], 'boolean');
                }

                // Link file to record
                $this->db->query(
                    "INSERT INTO bdus_file_links (file_id, table_name, record_id, sort)"
                    . " VALUES (?, ?, ?, ?)",
                    [$fileId, $tb, $recordId, 0],
                    'boolean'
                );
                $linked++;
            }

            $this->db->commit();
            $zip->close();
            @unlink($zipPath);
            @unlink($idxPath);

            $this->returnJson([
                'status'    => 'success',
                'code'      => 'ok_import_photos',
                'linked'    => $linked,
                'not_found' => $notFound,
                'total'     => $linked + $notFound,
            ]);

        } catch (\Throwable $e) {
            $this->db->rollBack();
            $zip->close();
            $this->log->error($e);
            $this->returnJson([
                'status' => 'error',
                'code'   => 'import_error_transaction',
                'detail' => $e->getMessage(),
            ]);
        }
    }

    // ── Private helpers ───────────────────────────────────────────────────────

    /** Returns [columns, preview_rows, total_count] for a CSV file. */
    private function previewCsvFile(string $path): array
    {
        return $this->previewRows($this->iterateCsvRows($path));
    }

    /** Returns [columns, preview_rows, total_count] for a JSON file. */
    private function previewJsonFile(string $path): array
    {
        return $this->previewRows(JsonStream::rows($path));
    }

    /** The first ten rows and the count, without keeping the others in memory. */
    private function previewRows(iterable $rows): array
    {
        $first = [];
        $count = 0;
        foreach ($rows as $row) {
            if ($count++ < 10) {
                $first[] = $row;
            }
        }
        return [$first ? array_keys($first[0]) : [], array_map('array_values', $first), $count];
    }

    /** Returns [feature_count, geometry_types[], property_names[]] for GeoJSON. */
    private function previewGeoJsonFile(string $path): array
    {
        $count    = 0;
        $geoTypes = [];
        $geoProps = [];
        foreach (JsonStream::features($path) as $feature) {
            $count++;
            if (isset($feature['geometry']['type'])) {
                $geoTypes[$feature['geometry']['type']] = true;
            }
            $geoProps += array_fill_keys(array_keys($feature['properties'] ?? []), true);
        }
        return [$count, array_keys($geoTypes), array_map('strval', array_keys($geoProps))];
    }

    /**
     * Reads a CSV into an array of associative rows.
     * Auto-detects delimiter (comma, semicolon, tab).
     */
    private function readCsvRows(string $path): array
    {
        return iterator_to_array($this->iterateCsvRows($path), false);
    }

    /**
     * Reads a CSV file one row at a time (a generator): memory stays flat however large the file is.
     * Rows are associative, keyed by the header line; short rows are padded.
     *
     * @return \Generator<int, array<string,string>>
     */
    private function iterateCsvRows(string $path): \Generator
    {
        $delim = $this->detectCsvDelimiter($path);
        $fh    = fopen($path, 'r');
        if ($fh === false) throw new \RuntimeException('Cannot open file');

        try {
            $headers = null;
            while (($line = fgetcsv($fh, 0, $delim)) !== false) {
                if ($headers === null) {
                    $headers = array_map('trim', $line);
                    continue;
                }
                // Pad short rows to match header count
                while (count($line) < count($headers)) $line[] = '';
                yield array_combine($headers, array_slice($line, 0, count($headers)));
            }
        } finally {
            fclose($fh);
        }
    }

    /**
     * The rows of an import file as an iterator: both formats are read as they go.
     *
     * @return iterable<int, array>
     */
    private function iterateImportRows(string $path, string $type): iterable
    {
        return $type === 'json' ? JsonStream::rows($path) : $this->iterateCsvRows($path);
    }

    /**
     * Reads the photo index CSV.
     * Normalises column names: accepts 'filename'/'file' and 'record_id'/'id'.
     */
    private function parseCsvIndex(string $path): array
    {
        $rows = $this->readCsvRows($path);
        return array_map(function (array $r): array {
            $vals = array_values($r);
            return [
                'filename'  => $r['filename'] ?? $r['file'] ?? ($vals[0] ?? null),
                'record_id' => $r['record_id'] ?? $r['id']  ?? ($vals[1] ?? null),
            ];
        }, $rows);
    }

    /** Auto-detects the most common delimiter in the first line of a CSV. */
    private function detectCsvDelimiter(string $path): string
    {
        $fh        = fopen($path, 'r');
        $firstLine = fgets($fh);
        fclose($fh);
        $counts = [
            ','  => substr_count($firstLine, ','),
            ';'  => substr_count($firstLine, ';'),
            "\t" => substr_count($firstLine, "\t"),
        ];
        arsort($counts);
        return array_key_first($counts);
    }

}

