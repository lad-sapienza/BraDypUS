<?php

/**
 * @copyright 2007-2026 Julian Bogdani
 * @license AGPL-3.0; see LICENSE
 */

namespace Bdus\Controllers;

use Lap\Archive;
use Lap\Exporter;
use Lap\Importer;
use Lap\LapException;
use Lap\Pdf;
use Lap\Plugin;
use Lap\RecordDrawings;
use Lap\Sheets;
use Lap\Style;
use SQL\ExportSearch;
use SQL\QueryFromRequest;
use Upload\Temp;
use Upload\UploadException;

/**
 * Laser Aided Profiler plugin: activation on a table, import and export of LAP databases.
 *
 *   POST   /api/config/table/{tb}/lap     activate, or change the settings   (super admin)
 *   DELETE /api/config/table/{tb}/lap     deactivate, data preserved         (super admin)
 *   GET    /api/config/table/{tb}/lap/style         the style and what to try it on  (super admin)
 *   POST   /api/config/table/{tb}/lap/style         store it                         (super admin)
 *   POST   /api/config/table/{tb}/lap/style/preview one drawing in a style as SVG    (super admin)
 *   POST   /api/lap/open                  take a file sent to /api/upload      (admin)
 *   POST   /api/lap/{tb}/preview          what the import would do           (admin)
 *   POST   /api/lap/{tb}/import           do it                              (admin)
 *   GET    /api/lap/{tb}/pending          drawings waiting for a record      (admin)
 *   POST   /api/lap/{tb}/attach           attach waiting drawings            (admin)
 *   GET    /api/lap/{tb}/export           the drawings as a LAP database       (admin)
 *   GET    /api/lap/{tb}/record/{id}      the drawings of a record           (read)
 *   GET    /api/lap/{tb}/drawing/{drawing} one drawing as SVG                (read)
 */
class Lap extends \Bdus\Controller
{
    public function activate(): void
    {
        $this->guarded('super_admin', function (): array {
            $tb = $this->table();
            if ((new \DB\Inspect($this->db))->isView($tb)) {
                throw new LapException('view_not_alterable');
            }
            $was      = !empty(Plugin::settings($this->cfg, $tb)['replace_by_id']);
            $settings = Plugin::validate($this->cfg, $tb, $this->post);
            Plugin::activate($this->db, $this->cfg, $tb, $settings);
            $plugin = Plugin::tableName($this->cfg, $tb);

            $result = [
                'code'       => 'lap_activated',
                'tb'         => $plugin,
                'settings'   => $settings,
                'resembling' => Plugin::resembling($this->db, $tb, $settings),
            ];
            // Switching the rule on or off changes which drawings are current: compute it again now.
            if ($was !== !empty($settings['replace_by_id'])) {
                $result['redraws'] = (new Importer(
                    $this->db, $this->cfg, $this->access(), rtrim(PROJ_DIR, '/'), $tb,
                    \Auth\CurrentUser::id() ?? 'anonymous', $this->log, $settings + ['table' => $plugin]
                ))->refresh();
            }

            return $result;
        });
    }

    public function deactivate(): void
    {
        $this->guarded('super_admin', function (): array {
            $tb = $this->table();
            Plugin::deactivate($this->db, $this->cfg, $tb);

            return ['code' => 'lap_deactivated'];
        });
    }

    public function getStyle(): void
    {
        $this->guarded('super_admin', function (): array {
            $tb = $this->table();
            $settings = Plugin::settings($this->cfg, $tb) ?? throw new LapException('lap_not_active');
            $drawings = $this->db->query(
                "SELECT d.id, d.lap_id, r.{$settings['match_field']} AS name
                   FROM bdus_lap_drawings d JOIN {$tb} r ON r.id = d.record_id
                  WHERE d.table_name = ? AND (d.superseded_by IS NULL OR d.superseded_by = '') ORDER BY d.lap_id, d.id",
                [$tb],
                'read'
            ) ?: [];

            return [
                'code'     => 'ok',
                'style'    => (object) ($settings['style'] ?? []),
                'defaults' => Style::defaults(),
                'fields'   => array_values(array_map(
                    static fn(array $f): array => ['name' => $f['name'], 'label' => $f['label'] ?? $f['name']],
                    $this->cfg->get("tables.{$tb}.fields") ?: []
                )),
                'drawings' => array_map(static fn(array $d): array => [
                    'id'    => (int) $d['id'],
                    'label' => trim((string) $d['name']) === (string) $d['lap_id'] ? (string) $d['lap_id'] : trim("{$d['name']} · {$d['lap_id']}", ' ·'),
                ], $drawings),
            ];
        });
    }

    /** Body: { style } — the whole style as wanted; what equals the defaults is not stored. */
    public function saveStyle(): void
    {
        $this->guarded('super_admin', fn(): array => [
            'code'  => 'lap_style_saved',
            'style' => (object) Plugin::saveStyle($this->db, $this->cfg, $this->table(), (array) ($this->post['style'] ?? [])),
        ]);
    }

    /**
     * Body: { drawing, style?, scale?, photo? } — nothing is stored.
     * Response: image/svg+xml; errors are the usual JSON.
     */
    public function previewStyle(): void
    {
        if (!\Auth\Authorization::can('super_admin')) {
            $this->returnJson(['status' => 'error', 'code' => 'not_enough_privilege']);
            return;
        }
        $this->forReader(function (RecordDrawings $drawings): void {
            $drawingId = (int) ($this->post['drawing'] ?? 0);
            $recordId  = $drawings->recordOf($drawingId) ?? throw new LapException('lap_drawing_not_found');
            $result = $drawings->svg($recordId, $drawingId, [
                'app'   => defined('APP') ? APP : '',
                'style' => (array) ($this->post['style'] ?? []),
                'scale' => max(1, min(100, (int) ($this->post['scale'] ?? 1))),
                'photo' => filter_var($this->post['photo'] ?? true, FILTER_VALIDATE_BOOLEAN),
            ]);
            $this->sendSvg($result['svg']);
        });
    }

    /**
     * Body: { upload_id } — a zip or JSON sent beforehand to `POST /api/upload`.
     * Response: { status, code, temp_id, databases }
     */
    public function open(): void
    {
        $this->guarded('admin', function (): array {
            $tempId = Temp::newId();
            $path   = Temp::forCurrentUser()->claim($this->post['upload_id'] ?? null, $tempId, 'lap');

            return ['code' => 'ok', 'temp_id' => $tempId, 'databases' => Archive::open($path)->databases()];
        });
    }

    /** Body: { temp_id, database, source?, decisions? } */
    public function preview(): void
    {
        $this->guarded('admin', fn(): array => ['code' => 'ok'] + $this->import(false));
    }

    /** Body: as preview. The upload is kept: a zip may hold several databases. */
    public function run(): void
    {
        $this->guarded('admin', function (): array {
            $result = ['code' => 'lap_imported'] + $this->import(true);

            // An archive with one database is of no further use, and it is large.
            $path = $this->archivePath();
            if (count(Archive::open($path)->databases()) === 1) {
                @unlink($path);
            }
            return $result;
        });
    }

    public function pending(): void
    {
        $this->guarded('admin', fn(): array => ['code' => 'ok', 'items' => $this->importer()->pendingReport()]);
    }

    /** Body: { decisions?: { uid: {record_id} | {create: true} } } — none: attach all that now match. */
    public function attach(): void
    {
        $this->guarded('admin', function (): array {
            $decisions = $this->post['decisions'] ?? null;

            return ['code' => 'lap_attached', 'attached' => $this->importer()->attachPending(is_array($decisions) ? $decisions : null)];
        });
    }

    /**
     * Query: the search parameters of the record export (`filter`, `qt`, `q`). Without them every
     * drawing of the table is exported, the waiting ones too. `scale` (1:n), `photo` (0 leaves the photos out),
     * `format` (A0…A4, default A0), `orientation` (portrait or landscape), `pdf` (1: plates.pdf too, if the
     * server can write it), `reduce` (1: a drawing too large for the page is drawn again at a scale of its own).
     * Response: application/zip; errors are the usual JSON.
     */
    public function sheets(): void
    {
        $zip = null;
        try {
            $tb = $this->table();
            if (!\Auth\Authorization::can('read', table: $tb)) {
                throw new LapException('not_enough_privilege');
            }
            set_time_limit(0);
            $drawings = new RecordDrawings($this->db, $this->cfg, rtrim(PROJ_DIR, '/'), $tb);
            $labels = [];
            foreach ($this->cfg->get("tables.{$tb}.fields") ?: [] as $field) {
                if (empty($field['hide'])) {
                    $labels[$field['name']] = $field['label'] ?? $field['name'];
                }
            }

            $zip = (string) tempnam(sys_get_temp_dir(), 'lapzip');
            $scale = max(1, min(100, (int) ($this->get['scale'] ?? 1)));
            $result = (new Sheets($drawings, new Pdf()))->write($zip, $this->listed($tb), [
                'app'         => defined('APP') ? APP : '',
                'scale'       => $scale,
                'photo'       => filter_var($this->get['photo'] ?? true, FILTER_VALIDATE_BOOLEAN),
                'format'      => $this->get['format'] ?? Sheets::DEFAULT_FORMAT,
                'orientation' => $this->get['orientation'] ?? 'portrait',
                'pdf'         => $this->get['pdf'] ?? false,
                'reduce'      => $this->get['reduce'] ?? false,
            ], $labels);

            header('Content-Type: application/zip');
            header(sprintf('Content-Disposition: attachment; filename="drawings_%s_1-%d_%s.zip"', $tb, $scale, date('Ymd_His')));
            header('Content-Length: ' . filesize($zip));
            // What the interface tells: how many drawings were drawn at a scale of their own, how many did not fit
            header("X-Lap-Reduced: {$result['reduced']}");
            header("X-Lap-Oversize: {$result['oversize']}");
            header('Access-Control-Expose-Headers: X-Lap-Reduced, X-Lap-Oversize');
            header('Cache-Control: private, no-store');
            \File\Send::file($zip);
        } catch (LapException $e) {
            $this->returnJson(['status' => 'error', 'code' => $e->getMessage()]);
        } catch (\InvalidArgumentException $e) {
            $this->returnJson(['status' => 'error', 'code' => 'invalid_parameters', 'detail' => $e->getMessage()]);
        } catch (\Throwable $e) {
            $this->log->error($e);
            $this->returnJson(['status' => 'error', 'code' => 'db_error']);
        } finally {
            $zip && is_file($zip) && unlink($zip);
        }
    }

    /**
     * The records of the list on screen, with drawings, in its order: what the user may read only,
     * as in any search.
     *
     * @return list<int>
     */
    private function listed(string $tb): array
    {
        $search = ExportSearch::fromParams($this->get['filter'] ?? null, $this->get['qt'] ?? null, $this->get['q'] ?? null);
        $fields = ['id' => 'id'];
        foreach ($this->cfg->get("tables.{$tb}.fields") ?: [] as $field) {
            $fields[$field['name']] = $field['label'] ?? $field['name'];
        }
        $query = new QueryFromRequest($this->db, $this->cfg, ['tb' => $tb, 'fields' => $fields] + $search, false);
        $sort = $this->get['sort_field'] ?? '';
        is_string($sort) && $sort !== '' && $query->setOrder($sort, $this->get['sort_dir'] ?? 'asc');

        $with = array_flip(array_column($this->db->query(
            'SELECT DISTINCT record_id FROM bdus_lap_drawings WHERE table_name = ? AND record_id IS NOT NULL AND (superseded_by IS NULL OR superseded_by = \'\')',
            [$tb],
            'read'
        ) ?: [], 'record_id'));

        $ids = [];
        foreach ($query->iterateResults() as $row) {
            isset($with[(int) $row['id']]) && $ids[(int) $row['id']] = (int) $row['id'];
        }
        return array_values($ids);
    }

    public function export(): void
    {
        if (!\Auth\Authorization::can('admin')) {
            $this->returnJson(['status' => 'error', 'code' => 'not_enough_privilege']);
            return;
        }
        $zip = null;
        try {
            set_time_limit(0);
            $tb = $this->table();
            if (Plugin::settings($this->cfg, $tb) === null) {
                throw new LapException('lap_not_active');
            }
            $recordIds = $this->searched($tb);

            $zip = (string) tempnam(sys_get_temp_dir(), 'lapzip');
            $result = (new Exporter($this->db, rtrim(PROJ_DIR, '/'), $tb))->write($zip, $recordIds);
            if ($result['missing']) {
                $this->log->warning("LAP export of {$tb}: {$result['missing']} resources are not on disk");
            }

            header('Content-Type: application/zip');
            header(sprintf('Content-Disposition: attachment; filename="lap_%s_%s.zip"', $tb, date('Ymd_His')));
            header('Content-Length: ' . filesize($zip));
            header('Cache-Control: private, no-store');
            \File\Send::file($zip);
        } catch (LapException $e) {
            $this->returnJson(['status' => 'error', 'code' => $e->getMessage()]);
        } catch (\InvalidArgumentException $e) {
            $this->returnJson(['status' => 'error', 'code' => 'invalid_parameters', 'detail' => $e->getMessage()]);
        } catch (\Throwable $e) {
            $this->log->error($e);
            $this->returnJson(['status' => 'error', 'code' => 'db_error']);
        } finally {
            $zip && is_file($zip) && unlink($zip);
        }
    }

    /** @return list<int>|null ids of the records the search finds; null when there is no search */
    private function searched(string $tb): ?array
    {
        $search = ExportSearch::fromParams($this->get['filter'] ?? null, $this->get['qt'] ?? null, $this->get['q'] ?? null);
        if ($search['type'] === 'all') {
            return null;
        }
        $query = new QueryFromRequest($this->db, $this->cfg, ['tb' => $tb, 'fields' => ['id' => 'id']] + $search, false);
        $ids = [];
        foreach ($query->iterateResults() as $row) {
            $ids[] = (int) $row['id'];
        }
        return $ids;
    }

    /** Anyone who may read the record may see its drawings. */
    public function drawings(): void
    {
        $this->forReader(function (RecordDrawings $drawings): void {
            $id = (int) ($this->get['id'] ?? 0);
            $this->mayRead($id);
            $this->returnJson(['status' => 'success', 'code' => 'ok', 'drawings' => $drawings->all($id), 'older' => $drawings->older($id)]);
        });
    }

    /**
     * Query: scale=<n> (1:n), photo=0 to leave the photos out, download=1.
     * Response: image/svg+xml; errors are the usual JSON.
     */
    public function drawing(): void
    {
        $this->forReader(function (RecordDrawings $drawings): void {
            $drawingId = (int) ($this->get['drawing'] ?? 0);
            $recordId  = $drawings->recordOf($drawingId) ?? throw new LapException('lap_drawing_not_found');
            $this->mayRead($recordId);

            $scale  = max(1, min(100, (int) ($this->get['scale'] ?? 1)));
            $result = $drawings->svg($recordId, $drawingId, [
                'app'   => defined('APP') ? APP : '',
                'scale' => $scale,
                'photo' => filter_var($this->get['photo'] ?? true, FILTER_VALIDATE_BOOLEAN),
            ]);

            $name = trim((string) preg_replace('/[^\p{L}\p{N}._-]+/u', '_', $result['caption']), '._') ?: 'drawing';
            $disposition = empty($this->get['download']) ? 'inline' : 'attachment';
            header(sprintf("Content-Disposition: %s; filename*=UTF-8''%s", $disposition, rawurlencode("{$name}_1-{$scale}.svg")));
            $this->sendSvg($result['svg']);
        });
    }

    private function sendSvg(string $svg): void
    {
        header('Content-Type: image/svg+xml; charset=utf-8');
        // Opened on its own, the file must not be able to load or run anything.
        header("Content-Security-Policy: default-src 'none'; img-src data:; style-src 'unsafe-inline'");
        header('Cache-Control: private, no-store');
        echo $svg;
    }

    private function mayRead(int $recordId): void
    {
        $tb = $this->table();
        if (!$this->access()->unrestricted('read', $tb) && !$this->access()->rowAllowed('read', $tb, $recordId)) {
            throw new LapException('not_enough_privilege');
        }
    }

    private function forReader(callable $action): void
    {
        try {
            $tb = $this->table();
            if (!\Auth\Authorization::can('read', table: $tb)) {
                throw new LapException('not_enough_privilege');
            }
            $action(new RecordDrawings($this->db, $this->cfg, rtrim(PROJ_DIR, '/'), $tb));
        } catch (LapException $e) {
            $this->returnJson(['status' => 'error', 'code' => $e->getMessage()]);
        } catch (\Throwable $e) {
            $this->log->error($e);
            $this->returnJson(['status' => 'error', 'code' => 'db_error']);
        }
    }

    private function import(bool $write): array
    {
        // A whole season is one JSON of tens or hundreds of MB, decoded at once.
        ini_set('memory_limit', '1024M');
        set_time_limit(0);

        $importer = $this->importer();   // first: it refuses a table without the plugin
        $archive  = Archive::open($this->archivePath());
        $database = (string) ($this->post['database'] ?? '');
        $source   = trim((string) ($this->post['source'] ?? '')) ?: basename($database, '.json');
        $decisions = $this->post['decisions'] ?? [];

        return $importer->run($archive, $database, $source, is_array($decisions) ? $decisions : [], $write);
    }

    /** The file opened by this user: unknown once imported, or after a day. */
    private function archivePath(): string
    {
        return Temp::forCurrentUser()->path($this->post['temp_id'] ?? null, 'lap')
            ?? throw new LapException('upload_not_found');
    }

    private function importer(): Importer
    {
        return new Importer(
            $this->db,
            $this->cfg,
            $this->access(),
            rtrim(PROJ_DIR, '/'),
            $this->table(),
            \Auth\CurrentUser::id() ?? 'anonymous',
            $this->log
        );
    }

    private function table(): string
    {
        $tb = $this->get['tb'] ?? '';
        if (!is_string($tb) || !in_array($tb, $this->cfg->get('tables.*.name') ?: [], true)
            || $this->cfg->get("tables.{$tb}.is_plugin") || $tb === \Auth\FileAccess::TABLE) {
            throw new LapException('missing_table');
        }
        return $tb;
    }

    private function guarded(string $privilege, callable $action): void
    {
        if (!\Auth\Authorization::can($privilege)) {
            $this->returnJson(['status' => 'error', 'code' => 'not_enough_privilege']);
            return;
        }
        try {
            $this->returnJson(['status' => 'success'] + $action());
        } catch (LapException $e) {
            $this->returnJson(['status' => 'error', 'code' => $e->getMessage(), 'detail' => $e->detail]);
        } catch (UploadException $e) {
            $this->returnJson(['status' => 'error', 'code' => $e->getMessage()]);
        } catch (\Throwable $e) {
            $this->log->error($e);
            $this->returnJson(['status' => 'error', 'code' => 'db_error', 'detail' => $e->getMessage()]);
        }
    }
}
