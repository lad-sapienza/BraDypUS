<?php

namespace Tests\Integration;

use Tests\Support\BdusTestCase;
use Upload\Temp;

/**
 * Integration tests for import_ctrl v5 endpoints:
 *   getTableFields(), importData(), importGeoJson(), importPhotos()
 *
 * Notes:
 * - $tb values use the full prefixed table name (e.g. "items") — the
 *   same format the frontend sends after calling listTables().
 * - The base BdusTestCase already creates files and file_links,
 *   so this class does NOT override createSchema().
 * - File-upload methods (previewFile, previewPhotos) are exercised indirectly:
 *   we plant the temp file the controller would create after move_uploaded_file,
 *   then call import* directly using the temp_id.
 * - Photo import tests require ext-zip; they are skipped when unavailable.
 */
class ImportCtrlTest extends BdusTestCase
{
    private const TB = 'items';

    // ── Helpers ───────────────────────────────────────────────────────────────

    /**
     * Creates a temp file with $content as if previewFile() already stored it.
     * Returns the temp_id to pass directly to importData() / importGeoJson().
     */
    private function plantTempFile(string $content, string $suffix = ''): string
    {
        return $this->plantImport($content, null, ltrim($suffix, '.') ?: 'data');
    }

    // ── getTableFields ────────────────────────────────────────────────────────

    public function testGetTableFieldsReturnsFieldList(): void
    {
        $ctrl = $this->makeController('Bdus\\Controllers\\Import', ['tb' => self::TB]);
        $res  = $this->callController($ctrl, 'getTableFields');

        $this->assertSame('success', $res['status']);
        $this->assertIsArray($res['fields']);
        $this->assertNotEmpty($res['fields']);
        $first = $res['fields'][0];
        $this->assertArrayHasKey('name',  $first);
        $this->assertArrayHasKey('label', $first);
        $this->assertArrayHasKey('type',  $first);
    }

    public function testGetTableFieldsMissingTbReturnsError(): void
    {
        $ctrl = $this->makeController('Bdus\\Controllers\\Import', []);
        $res  = $this->callController($ctrl, 'getTableFields');

        $this->assertSame('error', $res['status']);
        $this->assertSame('parameter_missing', $res['code']);
    }

    public function testGetTableFieldsUnknownTableIsRefused(): void
    {
        $ctrl = $this->makeController('Bdus\\Controllers\\Import', ['tb' => 'nonexistent_table']);
        $res  = $this->callController($ctrl, 'getTableFields');

        $this->assertSame('error', $res['status']);
        $this->assertSame('not_enough_privilege', $res['code']);
    }

    // ── importData (CSV) ──────────────────────────────────────────────────────

    public function testImportDataCsvInsertsNewRows(): void
    {
        $csv    = "name,description\nImport Item A,Desc A\nImport Item B,Desc B\n";
        $tempId = $this->plantTempFile($csv);

        $ctrl = $this->makeController('Bdus\\Controllers\\Import', [], [
            'temp_id'   => $tempId,
            'type'      => 'csv',
            'tb'        => self::TB,
            'mapping'   => ['name' => 'name', 'description' => 'description'],
            'key_field' => 'name',
        ]);
        $res = $this->callController($ctrl, 'importData');

        $this->assertSame('success', $res['status'], $res['code'] ?? '');
        $this->assertSame('ok_import_data', $res['code']);
        $this->assertSame(2, $res['inserted']);
        $this->assertSame(0, $res['updated']);
        $this->assertSame(2, $res['total']);
    }

    /**
     * The CSV is streamed (#54): walking 200 000 rows (about 16 MB of text, which as an array
     * would need well over 100 MB) keeps memory flat.
     */
    public function testCsvRowsAreStreamedNotLoadedInMemory(): void
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'bdus_csv_');
        $fh = fopen($path, 'w');
        fwrite($fh, "name,description\n");
        for ($i = 1; $i <= 200000; $i++) {
            fwrite($fh, "Bulk Item {$i},Some description that makes the row a bit longer {$i}\n");
        }
        fclose($fh);

        $ctrl = $this->makeController('Bdus\\Controllers\\Import');
        $m = new \ReflectionMethod($ctrl, 'iterateCsvRows');

        gc_collect_cycles();
        memory_reset_peak_usage();
        $before = memory_get_usage();
        $n = 0;
        foreach ($m->invoke($ctrl, $path) as $row) {
            $n++;
        }
        $growth = memory_get_peak_usage() - $before;
        @unlink($path);

        $this->assertSame(200000, $n);
        $this->assertLessThan(2 * 1024 * 1024, $growth, 'rows must be read one at a time');
    }

    public function testImportDataCsvManyRowsAreAllImported(): void
    {
        $rows = 3000;
        $csv  = "name,description\n";
        for ($i = 1; $i <= $rows; $i++) {
            $csv .= "Bulk Item {$i},Desc {$i}\n";
        }
        $ctrl = $this->makeController('Bdus\\Controllers\\Import', [], [
            'temp_id'   => $this->plantTempFile($csv),
            'type'      => 'csv',
            'tb'        => self::TB,
            'mapping'   => ['name' => 'name', 'description' => 'description'],
            'key_field' => 'name',
        ]);
        $res = $this->callController($ctrl, 'importData');
        $this->assertSame('success', $res['status'], $res['code'] ?? '');
        $this->assertSame($rows, $res['inserted']);

        // Importing the same file again updates, it does not duplicate.
        $ctrl = $this->makeController('Bdus\\Controllers\\Import', [], [
            'temp_id'   => $this->plantTempFile($csv),
            'type'      => 'csv',
            'tb'        => self::TB,
            'mapping'   => ['name' => 'name', 'description' => 'description'],
            'key_field' => 'name',
        ]);
        $again = $this->callController($ctrl, 'importData');
        $this->assertSame(0, $again['inserted']);
        $this->assertSame($rows, $again['updated']);

        static::$db->query("DELETE FROM " . self::TB . " WHERE name LIKE 'Bulk Item %'", [], 'boolean');
    }

    public function testImportDataCsvInsertViaApiKeyStoresNullCreatorNotZero(): void
    {
        // Regression test for issue #56: `creator` is a nullable FK to
        // bdus_users(id) on real tables — a falsy CurrentUser::id() (API-key
        // auth, which has no human identity by design) must map to null,
        // not 0, or the INSERT violates the FK constraint on every engine.
        // The `items` fixture here is plain TEXT with no FK (see
        // 25_api_keys.hurl 25e-bis for the real end-to-end FK check), but
        // this still verifies the code writes the intended value.
        // importData() requires a blanket 'edit' (writer, <=20) — self_writer
        // (25) doesn't satisfy it (no per-row ownership concept for a bulk
        // import), so the privilege here must match, not the 25 used for
        // saveRecord()/duplicateRecord()'s 'add_new' check elsewhere.
        \Auth\CurrentUser::set([
            'id' => 0, 'name' => 'API Key: CI key', 'privilege' => 20, 'is_api_key' => true,
        ]);

        $csv    = "name,description\nImport via API key,Desc\n";
        $tempId = $this->plantTempFile($csv);

        $ctrl = $this->makeController('Bdus\\Controllers\\Import', [], [
            'temp_id'   => $tempId,
            'type'      => 'csv',
            'tb'        => self::TB,
            'mapping'   => ['name' => 'name', 'description' => 'description'],
            'key_field' => 'name',
        ]);
        $res = $this->callController($ctrl, 'importData');

        $this->setPrivilege(1);

        $this->assertSame('success', $res['status'], $res['code'] ?? '');
        $this->assertSame(1, $res['inserted']);

        $row = static::$db->query(
            "SELECT creator FROM items WHERE name = 'Import via API key'", [], 'read'
        );
        $this->assertNull($row[0]['creator'], "creator must be null, not 0, for an API-key CSV import");

        static::$db->query("DELETE FROM items WHERE name = 'Import via API key'", [], 'boolean');
    }

    public function testImportDataCsvUpsertUpdatesExistingRow(): void
    {
        // Ensure "Import Item A" exists (may have been inserted by the previous test).
        $existing = static::$db->query(
            "SELECT id FROM items WHERE name = 'Import Item A'", [], 'read'
        );
        if (empty($existing)) {
            static::$db->execInTransaction(
                "INSERT INTO items (name, description) VALUES ('Import Item A', 'Old')"
            );
        }

        $csv    = "name,description\nImport Item A,Updated Desc\n";
        $tempId = $this->plantTempFile($csv);

        $ctrl = $this->makeController('Bdus\\Controllers\\Import', [], [
            'temp_id'   => $tempId,
            'type'      => 'csv',
            'tb'        => self::TB,
            'mapping'   => ['name' => 'name', 'description' => 'description'],
            'key_field' => 'name',
        ]);
        $res = $this->callController($ctrl, 'importData');

        $this->assertSame('success', $res['status'], $res['code'] ?? '');
        $this->assertSame(0, $res['inserted']);
        $this->assertSame(1, $res['updated']);

        $row = static::$db->query(
            "SELECT description FROM items WHERE name = 'Import Item A'", [], 'read'
        );
        $this->assertSame('Updated Desc', $row[0]['description']);
    }

    public function testImportDataMissingParamsReturnsError(): void
    {
        $ctrl = $this->makeController('Bdus\\Controllers\\Import', [], ['temp_id' => 'x']);
        $res  = $this->callController($ctrl, 'importData');

        $this->assertSame('error', $res['status']);
        $this->assertSame('parameter_missing', $res['code']);
    }

    public function testImportDataMissingTempFileReturnsError(): void
    {
        $ctrl = $this->makeController('Bdus\\Controllers\\Import', [], [
            'temp_id'   => 'does_not_exist_xyz',
            'type'      => 'csv',
            'tb'        => self::TB,
            'mapping'   => ['name' => 'name'],
            'key_field' => 'name',
        ]);
        $res = $this->callController($ctrl, 'importData');

        $this->assertSame('error', $res['status']);
        $this->assertSame('import_error_no_file', $res['code']);
    }

    public function testImportDataKeyFieldNotMappedReturnsError(): void
    {
        $csv    = "name,description\nSome Item,Desc\n";
        $tempId = $this->plantTempFile($csv);

        $ctrl = $this->makeController('Bdus\\Controllers\\Import', [], [
            'temp_id'   => $tempId,
            'type'      => 'csv',
            'tb'        => self::TB,
            'mapping'   => ['name' => 'name'],
            'key_field' => 'description', // not in mapping values
        ]);
        $res = $this->callController($ctrl, 'importData');

        $this->assertSame('error', $res['status']);
        $this->assertSame('import_error_no_key', $res['code']);
    }

    public function testImportDataInvalidDbFieldReturnsError(): void
    {
        $csv    = "name,description\nSome Item,Desc\n";
        $tempId = $this->plantTempFile($csv);

        $ctrl = $this->makeController('Bdus\\Controllers\\Import', [], [
            'temp_id'   => $tempId,
            'type'      => 'csv',
            'tb'        => self::TB,
            'mapping'   => ['name' => 'nonexistent_db_field'],
            'key_field' => 'nonexistent_db_field',
        ]);
        $res = $this->callController($ctrl, 'importData');

        $this->assertSame('error', $res['status']);
        $this->assertSame('import_error_invalid_field', $res['code']);
        $this->assertStringContainsString('nonexistent_db_field', $res['detail'] ?? '');
    }

    public function testImportDataNoMatchingCsvColumnsReturnsError(): void
    {
        $csv    = "name,description\nSome Item,Desc\n";
        $tempId = $this->plantTempFile($csv);

        $ctrl = $this->makeController('Bdus\\Controllers\\Import', [], [
            'temp_id'   => $tempId,
            'type'      => 'csv',
            'tb'        => self::TB,
            'mapping'   => ['colonna_fantasma' => 'name'], // 'colonna_fantasma' not in CSV
            'key_field' => 'name',
        ]);
        $res = $this->callController($ctrl, 'importData');

        $this->assertSame('error', $res['status']);
        $this->assertSame('import_error_mapping_mismatch', $res['code']);
        $this->assertStringContainsString('colonna_fantasma', $res['detail'] ?? '');
    }

    public function testImportDataEmptyCsvReturnsWarning(): void
    {
        $csv    = "name,description\n"; // header only, no data rows
        $tempId = $this->plantTempFile($csv);

        $ctrl = $this->makeController('Bdus\\Controllers\\Import', [], [
            'temp_id'   => $tempId,
            'type'      => 'csv',
            'tb'        => self::TB,
            'mapping'   => ['name' => 'name'],
            'key_field' => 'name',
        ]);
        $res = $this->callController($ctrl, 'importData');

        $this->assertSame('warning', $res['status']);
        $this->assertSame('ok_import_data', $res['code']);
        $this->assertSame(0, $res['total']);
        $this->assertNotEmpty($res['detail']);
    }

    public function testImportDataMalformedJsonReturnsError(): void
    {
        $tempId = $this->plantTempFile('this is not valid JSON at all');

        $ctrl = $this->makeController('Bdus\\Controllers\\Import', [], [
            'temp_id'   => $tempId,
            'type'      => 'json',
            'tb'        => self::TB,
            'mapping'   => ['name' => 'name'],
            'key_field' => 'name',
        ]);
        $res = $this->callController($ctrl, 'importData');

        $this->assertSame('error', $res['status']);
        $this->assertSame('import_error_parse', $res['code']);
    }

    public function testImportDataHandlesSemicolonDelimiter(): void
    {
        $csv    = "name;description\nSemicolon Item;Semicolon Desc\n";
        $tempId = $this->plantTempFile($csv);

        $ctrl = $this->makeController('Bdus\\Controllers\\Import', [], [
            'temp_id'   => $tempId,
            'type'      => 'csv',
            'tb'        => self::TB,
            'mapping'   => ['name' => 'name', 'description' => 'description'],
            'key_field' => 'name',
        ]);
        $res = $this->callController($ctrl, 'importData');

        $this->assertSame('success', $res['status'], $res['code'] ?? '');
        $this->assertSame(1, $res['inserted']);
    }

    // ── importData (JSON) ─────────────────────────────────────────────────────

    public function testImportDataJsonInsertsNewRow(): void
    {
        $json   = json_encode([['name' => 'JSON Import Item', 'description' => 'From JSON']]);
        $tempId = $this->plantTempFile($json);

        $ctrl = $this->makeController('Bdus\\Controllers\\Import', [], [
            'temp_id'   => $tempId,
            'type'      => 'json',
            'tb'        => self::TB,
            'mapping'   => ['name' => 'name', 'description' => 'description'],
            'key_field' => 'name',
        ]);
        $res = $this->callController($ctrl, 'importData');

        $this->assertSame('success', $res['status'], $res['code'] ?? '');
        $this->assertSame(1, $res['inserted']);
    }

    public function testImportDataJsonEnvelopeFormat(): void
    {
        $json   = json_encode(['data' => [['name' => 'JSON Envelope Item', 'description' => 'Envelope']]]);
        $tempId = $this->plantTempFile($json);

        $ctrl = $this->makeController('Bdus\\Controllers\\Import', [], [
            'temp_id'   => $tempId,
            'type'      => 'json',
            'tb'        => self::TB,
            'mapping'   => ['name' => 'name', 'description' => 'description'],
            'key_field' => 'name',
        ]);
        $res = $this->callController($ctrl, 'importData');

        $this->assertSame('success', $res['status'], $res['code'] ?? '');
        $this->assertSame(1, $res['inserted']);
    }

    // ── importGeoJson ─────────────────────────────────────────────────────────

    public function testImportGeoJsonMissingParamsReturnsError(): void
    {
        $ctrl = $this->makeController('Bdus\\Controllers\\Import', [], [
            'temp_id' => 'x',
            'tb'      => self::TB,
            // missing geo_prop and key_field
        ]);
        $res = $this->callController($ctrl, 'importGeoJson');

        $this->assertSame('error', $res['status']);
        $this->assertSame('parameter_missing', $res['code']);
    }

    public function testImportGeoJsonWorksForAnyTable(): void
    {
        // In v5 geodata is stored in bdus_geodata (table_link, id_link, geometry),
        // so ANY user table can receive GeoJSON regardless of its field config.
        // An empty FeatureCollection should succeed with 0 rows imported.
        $geojson = json_encode(['type' => 'FeatureCollection', 'features' => []]);
        $tempId  = $this->plantTempFile($geojson);

        $ctrl = $this->makeController('Bdus\\Controllers\\Import', [], [
            'temp_id'   => $tempId,
            'tb'        => 'tags',
            'geo_prop'  => 'id',
            'key_field' => 'id',
        ]);
        $res = $this->callController($ctrl, 'importGeoJson');

        $this->assertSame('success', $res['status']);
    }

    public function testImportGeoJsonEmptyCollectionSucceeds(): void
    {
        $geojson = json_encode(['type' => 'FeatureCollection', 'features' => []]);
        $tempId  = $this->plantTempFile($geojson);

        // items has geo_data with type=geodata in the fixture config
        $ctrl = $this->makeController('Bdus\\Controllers\\Import', [], [
            'temp_id'   => $tempId,
            'tb'        => self::TB,
            'geo_prop'  => 'id',
            'key_field' => 'id',
        ]);
        $res = $this->callController($ctrl, 'importGeoJson');

        $this->assertSame('success', $res['status'], $res['code'] ?? '');
        $this->assertSame(0, $res['updated']);
        $this->assertSame(0, $res['total']);
    }

    public function testImportGeoJsonUpdatesGeometry(): void
    {
        // Insert a record and immediately import a GeoJSON feature pointing to it.
        $name = 'GeoItem_' . bin2hex(random_bytes(4));
        static::$db->query("INSERT INTO items (name) VALUES (?)", [$name], 'id');

        $geojson = json_encode([
            'type'     => 'FeatureCollection',
            'features' => [[
                'type'       => 'Feature',
                'geometry'   => ['type' => 'Point', 'coordinates' => [12.4964, 41.9028]],
                'properties' => ['name' => $name],
            ]],
        ]);
        $tempId = $this->plantTempFile($geojson);

        $ctrl = $this->makeController('Bdus\\Controllers\\Import', [], [
            'temp_id'   => $tempId,
            'tb'        => self::TB,
            'geo_prop'  => 'name',
            'key_field' => 'name',
        ]);
        $res = $this->callController($ctrl, 'importGeoJson');

        $this->assertSame('success', $res['status'], $res['code'] ?? '');
        $this->assertSame(1, $res['updated']);
        $this->assertSame(0, $res['not_found']);
        $this->assertSame(1, $res['total']);

        // Verify the geometry was actually written to bdus_geodata.
        $geo = static::$db->query(
            "SELECT geometry FROM bdus_geodata WHERE table_link = ? LIMIT 1",
            [self::TB], 'read'
        );
        $this->assertNotEmpty($geo);
        $this->assertStringContainsStringIgnoringCase('POINT', $geo[0]['geometry']);
    }

    public function testImportGeoJsonNotFoundFeaturesCountedCorrectly(): void
    {
        $geojson = json_encode([
            'type'     => 'FeatureCollection',
            'features' => [
                [
                    'type'       => 'Feature',
                    'geometry'   => ['type' => 'Point', 'coordinates' => [12.5, 41.9]],
                    'properties' => ['name' => '__no_such_name__99999'],
                ],
            ],
        ]);
        $tempId = $this->plantTempFile($geojson);

        $ctrl = $this->makeController('Bdus\\Controllers\\Import', [], [
            'temp_id'   => $tempId,
            'tb'        => self::TB,
            'geo_prop'  => 'name',
            'key_field' => 'name',
        ]);
        $res = $this->callController($ctrl, 'importGeoJson');

        $this->assertSame('success', $res['status'], $res['code'] ?? '');
        $this->assertSame(0, $res['updated']);
        $this->assertSame(1, $res['not_found']);
        $this->assertSame(1, $res['total']);
    }

    // ── importPhotos ──────────────────────────────────────────────────────────

    public function testImportPhotosMissingParamsReturnsError(): void
    {
        $ctrl = $this->makeController('Bdus\\Controllers\\Import', [], []);
        $res  = $this->callController($ctrl, 'importPhotos');

        $this->assertSame('error', $res['status']);
        $this->assertSame('parameter_missing', $res['code']);
    }

    public function testImportPhotosMissingTempFilesReturnsError(): void
    {
        $ctrl = $this->makeController('Bdus\\Controllers\\Import', [], [
            'temp_id' => 'totally_missing_id',
            'tb'      => self::TB,
        ]);
        $res = $this->callController($ctrl, 'importPhotos');

        $this->assertSame('error', $res['status']);
        $this->assertSame('import_error_no_file', $res['code']);
    }

    public function testImportPhotosLinksFilesToRecords(): void
    {
        if (!extension_loaded('zip')) {
            $this->markTestSkipped('ext-zip not available');
        }

        if (!defined('PROJ_DIR')) {
            define('PROJ_DIR', sys_get_temp_dir() . '/bdus_test_proj/');
        }
        @mkdir(constant('PROJ_DIR') . 'files/', 0755, true);

        // Pick an existing record
        $rows = static::$db->query("SELECT id FROM items LIMIT 1", [], 'read');
        $this->assertNotEmpty($rows, 'Need at least one item record');
        $recordId = $rows[0]['id'];

        // Build a ZIP in memory
        $tempZipFile = sys_get_temp_dir() . '/bdus_build_test.zip';
        $zip = new \ZipArchive();
        $zip->open($tempZipFile, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        $zip->addFromString('photo1.jpg', 'fake_image_bytes');
        $zip->close();

        // As the interface does: both files sent to /api/upload, then previewed
        $preview = $this->callController($this->makeController('Bdus\\Controllers\\Import', [], [
            'zip_upload_id'   => $this->send((string) file_get_contents($tempZipFile)),
            'index_upload_id' => $this->send("filename,record_id\nphoto1.jpg,{$recordId}\n"),
            'tb'              => self::TB,
        ]), 'previewPhotos');
        @unlink($tempZipFile);
        $this->assertSame([], $preview['missing_files']);
        $tempId = $preview['temp_id'];

        $ctrl = $this->makeController('Bdus\\Controllers\\Import', [], [
            'temp_id' => $tempId,
            'tb'      => self::TB,
        ]);
        $res = $this->callController($ctrl, 'importPhotos');

        $this->assertSame('success', $res['status'], $res['code'] ?? '');
        $this->assertSame(1, $res['linked']);
        $this->assertSame(0, $res['not_found']);

        $fileRows = static::$db->query(
            "SELECT id, uuid, ext, filename FROM bdus_files WHERE creator = 'import'", [], 'read'
        );
        $this->assertNotEmpty($fileRows);
        $file = $fileRows[0];

        // Regression: the physical file must be named {uuid}.{ext} — every
        // consumer (FileGallery.vue, FilesView.vue) builds the URL that way.
        // A prior bug wrote it under "{basename}_{random suffix}.{ext}" instead,
        // so the URL 404'd for every bulk-imported photo.
        $this->assertTrue(\File\Store::isUuid($file['uuid']), 'an imported file gets a canonical uuid');
        $expectedPath = constant('PROJ_DIR') . 'files/' . $file['uuid'] . '.' . $file['ext'];
        $this->assertFileExists($expectedPath, 'Physical file must be saved as {uuid}.{ext}');
        $this->assertFileDoesNotExist(constant('PROJ_DIR') . 'files/' . $file['id'] . '.' . $file['ext'], 'never under the integer id');

        // `filename` is metadata only and must stay the clean original
        // basename — the same prior bug also stored the random-suffixed name here.
        $this->assertSame('photo1', $file['filename']);

        $linkRows = static::$db->query(
            "SELECT * FROM bdus_file_links WHERE table_name = ? AND record_id = ?",
            [self::TB, $recordId],
            'read'
        );
        $this->assertNotEmpty($linkRows);

        @unlink($expectedPath);
    }

    public function testImportPhotosNotFoundCountedWhenPhotoMissingFromZip(): void
    {
        if (!extension_loaded('zip')) {
            $this->markTestSkipped('ext-zip not available');
        }

        if (!defined('PROJ_DIR')) {
            define('PROJ_DIR', sys_get_temp_dir() . '/bdus_test_proj/');
        }
        @mkdir(constant('PROJ_DIR') . 'files/', 0755, true);

        $rows = static::$db->query("SELECT id FROM items LIMIT 1", [], 'read');
        $this->assertNotEmpty($rows);
        $recordId = $rows[0]['id'];

        // ZIP contains only 'present.jpg'; index also lists 'missing.jpg'
        $tempZip = sys_get_temp_dir() . '/bdus_build_test2.zip';
        $zip = new \ZipArchive();
        $zip->open($tempZip, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        $zip->addFromString('present.jpg', 'fake_bytes');
        $zip->close();

        $tempId = $this->plantTempFile((string) file_get_contents($tempZip), '.zip');
        $this->plantImport("filename,record_id\npresent.jpg,{$recordId}\nmissing.jpg,{$recordId}\n", $tempId, 'csv');
        @unlink($tempZip);

        $ctrl = $this->makeController('Bdus\\Controllers\\Import', [], [
            'temp_id' => $tempId,
            'tb'      => self::TB,
        ]);
        $res = $this->callController($ctrl, 'importPhotos');

        $this->assertSame('success', $res['status'], $res['code'] ?? '');
        $this->assertSame(1, $res['linked']);
        $this->assertSame(1, $res['not_found']);
        $this->assertSame(2, $res['total']);
    }

    // ── Privilege checks ──────────────────────────────────────────────────────

    public function testImportDataRequiresEditPrivilege(): void
    {
        $this->setPrivilege(99);

        $ctrl = $this->makeController('Bdus\\Controllers\\Import', [], [
            'temp_id'   => 'x',
            'type'      => 'csv',
            'tb'        => self::TB,
            'mapping'   => ['name' => 'name'],
            'key_field' => 'name',
        ]);
        $res = $this->callController($ctrl, 'importData');
        $this->assertSame('not_enough_privilege', $res['code']);

        $this->setPrivilege(1);
    }

    public function testGetTableFieldsRequiresReadPrivilege(): void
    {
        $this->setPrivilege(99);

        $ctrl = $this->makeController('Bdus\\Controllers\\Import', ['tb' => self::TB]);
        $res  = $this->callController($ctrl, 'getTableFields');
        $this->assertSame('not_enough_privilege', $res['code']);

        $this->setPrivilege(1);
    }

    // ── Large files: chunks, streaming, ownership ─────────────────────────────

    /** Sends a file to /api/upload in pieces and returns the upload id. */
    private function send(string $bytes, int $pieces = 3): string
    {
        $id   = '';
        $path = tempnam(sys_get_temp_dir(), 'bdus_chunk_');
        foreach (str_split($bytes, max(1, (int) ceil(strlen($bytes) / $pieces))) as $index => $piece) {
            file_put_contents($path, $piece);
            $_FILES = ['chunk' => ['tmp_name' => $path, 'error' => UPLOAD_ERR_OK]];
            $res = $this->callController(
                $this->makeController('Bdus\\Controllers\\Upload', [], ['index' => $index, 'upload_id' => $id]),
                'chunk'
            );
            $this->assertSame('success', $res['status'], $res['code']);
            $id = $res['upload_id'];
        }
        $_FILES = [];
        unlink($path);

        return $id;
    }

    private function preview(string $type, string $bytes): array
    {
        return $this->callController($this->makeController('Bdus\\Controllers\\Import', [], [
            'type' => $type, 'tb' => self::TB, 'upload_id' => $this->send($bytes),
        ]), 'previewFile');
    }

    private function importRows(string $type, string $tempId): array
    {
        return $this->callController($this->makeController('Bdus\\Controllers\\Import', [], [
            'temp_id' => $tempId, 'type' => $type, 'tb' => self::TB,
            'mapping' => ['name' => 'name'], 'key_field' => 'name',
        ]), 'importData');
    }

    private function countNamed(string $like): int
    {
        return (int) static::$db->query('SELECT COUNT(*) AS n FROM items WHERE name LIKE ?', [$like], 'read')[0]['n'];
    }

    public function testChunkedUploadIsPreviewedAndImported(): void
    {
        $preview = $this->preview('csv', "name\nChunked one\nChunked two\n");
        $this->assertSame(2, $preview['count']);
        $this->assertSame(['name'], $preview['columns']);

        $this->assertSame(2, $this->importRows('csv', $preview['temp_id'])['inserted']);
        $this->assertSame(2, $this->countNamed('Chunked %'));
    }

    public function testJsonIsStreamedInBothShapes(): void
    {
        foreach (['[{"name":"Streamed a"}]', ' {"meta":1,"data":[{"name":"Streamed b"}]}'] as $json) {
            $preview = $this->preview('json', $json);
            $this->assertSame(1, $preview['count']);
            $this->assertSame(1, $this->importRows('json', $preview['temp_id'])['inserted']);
        }
        $this->assertSame(0, $this->preview('json', '{"other":[]}')['count']);
        $this->assertSame('import_error_parse', $this->preview('json', '"a string"')['code']);
    }

    public function testJsonCutHalfWayImportsNothing(): void
    {
        // Preview would refuse it: put it where an import looks, as a damaged file would be.
        $tempId = $this->plantTempFile('[{"name":"Cut one"},{"name":"Cut two"},{"na');
        $res = $this->importRows('json', $tempId);

        $this->assertSame('error', $res['status']);
        $this->assertSame('import_error_parse', $res['code']);
        $this->assertSame(0, $this->countNamed('Cut %'));
    }

    public function testGeoJsonPreviewReadsTypesAndProperties(): void
    {
        $preview = $this->preview('geojson', '{"features":[{"type":"Feature","geometry":{"type":"Point","coordinates":[1,2]},'
            . '"properties":{"code":"a"}},{"type":"Feature","geometry":null,"properties":{"other":1}}],"type":"FeatureCollection"}');

        $this->assertSame(2, $preview['count']);
        $this->assertSame(['Point'], $preview['geometry_types']);
        $this->assertSame(['code', 'other'], $preview['geo_props']);
    }

    public function testJsonMemoryDoesNotGrowWithTheFile(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'bdus_big_');
        $handle = fopen($path, 'w');
        fwrite($handle, '[');
        for ($i = 0; $i < 50000; $i++) {
            fwrite($handle, ($i ? ',' : '') . '{"name":"Big ' . $i . '","description":"' . str_repeat('x', 200) . '"}');
        }
        fwrite($handle, ']');
        fclose($handle);

        gc_collect_cycles();
        memory_reset_peak_usage();
        $before = memory_get_usage();
        $n = 0;
        foreach (\Upload\JsonStream::rows($path) as $row) {
            $n++;
        }
        $growth = memory_get_peak_usage() - $before;
        unlink($path);

        $this->assertSame(50000, $n);
        $this->assertLessThan(4 * 1024 * 1024, $growth, 'a 12 MB file must not be held in memory');
    }

    public function testNobodyElseCanUseAnUploadOrAnImport(): void
    {
        $upload = $this->send("name\nMine\n");
        $temp   = $this->plantTempFile("name\nMine\n");
        \Auth\CurrentUser::set(['id' => 99, 'privilege' => 1, 'name' => 'x', 'email' => 'x@example.com', 'app' => 'test']);
        try {
            $res = $this->callController($this->makeController('Bdus\\Controllers\\Import', [], [
                'type' => 'csv', 'tb' => self::TB, 'upload_id' => $upload,
            ]), 'previewFile');
            $this->assertSame('upload_not_found', $res['code']);
            $this->assertSame('import_error_no_file', $this->importRows('csv', $temp)['code']);
        } finally {
            $this->setPrivilege(1);
        }
    }

    public function testIdsThatAreNotIdsFindNothing(): void
    {
        foreach (['../../etc/passwd', str_repeat('a', 31), 'x/../' . str_repeat('a', 32)] as $id) {
            $this->assertSame('import_error_no_file', $this->importRows('csv', $id)['code'], $id);
            $this->assertNull(Temp::forCurrentUser()->path($id, 'data'));
        }
    }

    public function testChunksMustArriveInOrder(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'bdus_chunk_');
        file_put_contents($path, 'abc');
        $temp = Temp::forCurrentUser();
        $id   = $temp->addChunk(null, 0, $path);

        try {
            $temp->addChunk($id, 2, $path);
            $this->fail('accepted');
        } catch (\Upload\UploadException $e) {
            $this->assertSame('upload_out_of_order', $e->getMessage());
        } finally {
            unlink($path);
        }
    }

    public function testUploadNeedsTheRightToImport(): void
    {
        $this->setPrivilege(30);
        try {
            $res = $this->callController($this->makeController('Bdus\\Controllers\\Upload', [], ['index' => 0]), 'chunk');
            $this->assertSame('not_enough_privilege', $res['code']);
        } finally {
            $this->setPrivilege(1);
        }
    }

    /** The interface blocks the import unless the preview names the geodata field. */
    public function testGeoJsonPreviewSaysWhetherTheTableHasGeodata(): void
    {
        $json = '{"type":"FeatureCollection","features":[]}';

        foreach ([self::TB => 'geodata', 'reviews' => null, '' => null] as $tb => $expected) {
            $res = $this->callController($this->makeController('Bdus\\Controllers\\Import', [], [
                'type' => 'geojson', 'tb' => $tb, 'upload_id' => $this->send($json),
            ]), 'previewFile');

            $this->assertSame('success', $res['status'], $tb);
            $this->assertArrayHasKey('geo_field', $res);
            $this->assertSame($expected, $res['geo_field'], $tb);
        }
    }
}
