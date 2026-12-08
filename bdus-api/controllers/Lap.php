<?php

/**
 * @copyright 2007-2026 Julian Bogdani
 * @license AGPL-3.0; see LICENSE
 */

namespace Bdus\Controllers;

use Lap\Archive;
use Lap\Importer;
use Lap\LapException;
use Lap\Plugin;
use Upload\Temp;
use Upload\UploadException;

/**
 * Laser Aided Profiler plugin: activation on a table and import of LAP databases.
 *
 *   POST   /api/config/table/{tb}/lap     activate, or change the settings   (super admin)
 *   DELETE /api/config/table/{tb}/lap     deactivate, data preserved         (super admin)
 *   POST   /api/lap/open                  take a file sent to /api/upload      (admin)
 *   POST   /api/lap/{tb}/preview          what the import would do           (admin)
 *   POST   /api/lap/{tb}/import           do it                              (admin)
 *   GET    /api/lap/{tb}/pending          drawings waiting for a record      (admin)
 *   POST   /api/lap/{tb}/attach           attach waiting drawings            (admin)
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
            $settings = Plugin::validate($this->cfg, $tb, $this->post);
            Plugin::activate($this->db, $this->cfg, $tb, $settings);

            return ['code' => 'lap_activated', 'tb' => Plugin::tableName($this->cfg, $tb), 'settings' => $settings];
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
