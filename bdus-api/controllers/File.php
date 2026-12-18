<?php

namespace Bdus\Controllers;

/**
 * @copyright 2007-2025 Julian Bogdani
 * @license AGPL-3.0; see LICENSE
 */

use \Intervention\Image\ImageManager;
use \Intervention\Image\Drivers\Gd\Driver;

class File extends \Bdus\Controller
{
	/**
	 * Rotates or flips the stored image itself (the original binary, saved in place).
	 *
	 * POST /api/file/{fileId}/transform
	 * Body: { op: rotate_left | rotate_right | flip_h | flip_v }
	 *
	 * The uuid and the metadata are kept; the derived versions die with the old pixels.
	 * Only JPEG, PNG and WebP are handled (an animated GIF or a vector file would be damaged).
	 *
	 * Response: { status, code: ok_file_transformed }
	 */
	public function transformFile(): void
	{
		// Cheap pre-gate: nothing at all to change anywhere. The per-file rules follow.
		if (!\Auth\Authorization::canOnSomeTable('edit')) {
			$this->returnJson(['status' => 'error', 'code' => 'not_enough_privilege']);
			return;
		}

		$fileId = (int)($this->get['fileId'] ?? 0);
		$op     = (string)($this->post['op'] ?? '');
		if (!$fileId || !in_array($op, ['rotate_left', 'rotate_right', 'flip_h', 'flip_v'], true)) {
			$this->returnJson(['status' => 'error', 'code' => 'parameter_missing']);
			return;
		}
		if (!$this->fileAccess()->mayChange('update', $fileId)) {
			$this->returnJson(['status' => 'error', 'code' => 'not_enough_privilege']);
			return;
		}

		$rows = $this->db->query("SELECT uuid, ext FROM bdus_files WHERE id = ?", [$fileId], 'read');
		if (empty($rows)) {
			$this->returnJson(['status' => 'error', 'code' => 'record_not_found']);
			return;
		}
		$uuid = (string) $rows[0]['uuid'];
		$ext  = strtolower((string) $rows[0]['ext']);
		$path = \File\Store::path(PROJ_DIR, $uuid, $ext);

		if (!in_array($ext, ['jpg', 'jpeg', 'png', 'webp'], true) || !is_file($path)) {
			$this->returnJson(['status' => 'error', 'code' => 'img_not_transformable']);
			return;
		}

		try {
			$im  = (new ImageManager(new Driver()))->decode($path);
			match ($op) {
				'rotate_left'  => $im->rotate(-90),  // Intervention's positive angle is clockwise here (checked by the test)
				'rotate_right' => $im->rotate(90),
				'flip_h'       => $im->flip(\Intervention\Image\Direction::HORIZONTAL),
				'flip_v'       => $im->flip(\Intervention\Image\Direction::VERTICAL),
			};
			// Written aside and moved in, so a failure never leaves a half-written original.
			$tmp = $path . '.tmp' . getmypid();
			$encoder = match ($ext) {
				'png'   => new \Intervention\Image\Encoders\PngEncoder(),
				'webp'  => new \Intervention\Image\Encoders\WebpEncoder(95),
				default => new \Intervention\Image\Encoders\JpegEncoder(95),
			};
			$im->encode($encoder)->save($tmp);
			if (!rename($tmp, $path)) {
				@unlink($tmp);
				throw new \RuntimeException('rename failed');
			}
			clearstatcache(true, $path);

			\Image\Derivative::purgeFile(PROJ_DIR, $uuid);

			$this->returnJson(['status' => 'success', 'code' => 'ok_file_transformed']);
		} catch (\Throwable $th) {
			$this->log->error($th);
			$this->returnJson(['status' => 'error', 'code' => 'img_not_transformed']);
		}
	}

	/**
	 * Returns a page of the files the principal may read — the lookup behind the "attach an existing
	 * file" picker and the details drawer / preview of the files table.
	 *
	 * The files table itself is listed, filtered, sorted and exported like any table, through
	 * `POST /api/records/bdus_files` (see Record::getRecords and File\RowExtras).
	 *
	 * GET /api/files?page=1&per_page=25&search=foo&ids=1,2,3
	 *
	 * `search` matches (case-insensitively, via LIKE) against filename, description, keywords,
	 * attribution and every other textual field; if it is a plain integer it also matches the file
	 * id exactly. `ids` restricts the list to exactly those files (at most 100).
	 *
	 * Response: { status, total, page, per_page, fields, files: [{ id, uuid, ext, filename, …the
	 *   configured fields, is_image, links: [{ tb, record_id }], can_update, can_delete }] }
	 * With a single id in `ids`, a file the principal may change also carries
	 * `field_limits` { field: { allowed_values, auto_value } } when group rules restrict it.
	 */
	public function getFiles(): void
	{
		// What the principal may see is decided by Auth\FileAccess: files it is granted directly
		// (a rule on bdus_files) plus files attached to records it may read.
		[$readSql, $readVals] = $this->fileAccess()->readCondition('f');
		if ($readSql === '1=0') {
			$this->returnJson(['status' => 'error', 'code' => 'not_enough_privilege']);
			return;
		}

		$page    = max(1, (int)($this->get['page']     ?? 1));
		$perPage = max(5, min(100, (int)($this->get['per_page'] ?? 25)));
		$search  = trim((string)($this->get['search'] ?? ''));
		$offset  = ($page - 1) * $perPage;

		try {
			$conditions = [];
			$params     = [];

			if ($search !== '') {
				$needle    = '%' . $search . '%';
				$like      = \SQL\Like::operator($this->db->getEngine());
				// filename, description, keywords, attribution, and every other configured text field
				$textFlds  = ['filename', 'description', 'keywords', 'attribution'];
				foreach (\File\Fields::all($this->cfg) as $name => $type) {
					if (in_array($type, ['text', 'long_text', 'md'], true) && !in_array($name, $textFlds, true)
						&& !in_array($name, \File\Fields::PROTECTED, true)) {
						$textFlds[] = $name;
					}
				}
				$searchOr  = array_map(fn($c) => "f.{$c} {$like} ?", $textFlds);
				$searchVal = array_fill(0, count($textFlds), $needle);
				if (ctype_digit($search)) {
					$searchOr[]  = 'f.id = ?';
					$searchVal[] = (int) $search;
				}
				$conditions[] = '(' . implode(' OR ', $searchOr) . ')';
				$params = array_merge($params, $searchVal);
			}

			// ids=1,2,3: exactly these files (the ones of a record, one to open in a drawer)
			if (isset($this->get['ids']) && is_string($this->get['ids']) && $this->get['ids'] !== '') {
				$ids = array_values(array_unique(array_map('intval', array_filter(explode(',', $this->get['ids']), 'ctype_digit'))));
				$ids = array_slice($ids, 0, 100);
				if (!$ids) {
					$conditions[] = '1 = 0';
				} else {
					$conditions[] = 'f.id IN (' . implode(',', $ids) . ')';
				}
			}

			if ($readSql !== '1=1') {
				$conditions[] = $readSql;
				$params       = array_merge($params, $readVals);
			}

			$whereSql = $conditions ? ('WHERE ' . implode(' AND ', $conditions)) : '';

			$countRow = $this->db->query("SELECT COUNT(*) AS cnt FROM bdus_files f {$whereSql}", $params, 'read');
			$total    = (int)($countRow[0]['cnt'] ?? 0);

			// The configured columns (the system ones and any custom field), nothing else
			$types   = \File\Fields::all($this->cfg);
			$colsSql = implode(', ', array_map(fn($c) => "f.{$c}", array_unique(array_merge(['id', 'uuid', 'ext', 'filename'], array_keys($types)))));
			$rows    = $this->db->query(
				"SELECT {$colsSql} FROM bdus_files f {$whereSql} ORDER BY f.id DESC LIMIT ? OFFSET ?",
				[...$params, $perPage, $offset],
				'read'
			) ?: [];

			// Booleans as booleans; then what every listing of files adds (File\RowExtras)
			foreach ($rows as &$r) {
				foreach ($types as $name => $type) {
					if ($type === 'boolean' && array_key_exists($name, $r) && $r[$name] !== null) {
						$r[$name] = (bool) $r[$name];
					}
				}
			}
			unset($r);
			$files = \File\RowExtras::apply($this->db, $this->fileAccess(), $rows);

			// One file asked by id (the details drawer): add what group rules accept in its fields.
			if (isset($ids) && count($ids) === 1 && !empty($files[0]['can_update'])) {
				$limits = [];
				$names  = array_map(fn($n) => ['name' => $n], array_keys($types));
				$restricted = (new \Record\FieldOptions($this->db, $this->cfg, $this->access()))
					->restrict(\Auth\FileAccess::TABLE, $names, $ids[0]);
				foreach ($restricted as $f) {
					if (isset($f['allowed_values'])) {
						$limits[$f['name']] = ['allowed_values' => $f['allowed_values'], 'auto_value' => $f['auto_value']];
					}
				}
				if ($limits) {
					$files[0]['field_limits'] = $limits;
				}
			}

			$this->returnJson([
				'status'   => 'success',
				'total'    => $total,
				'page'     => $page,
				'per_page' => $perPage,
				'fields'   => \File\Fields::describe($this->cfg),
				'files'    => $files,
			]);

		} catch (\Throwable $e) {
			$this->log->error($e);
			$this->returnJson(['status' => 'error', 'code' => 'db_error', 'detail' => $e->getMessage()]);
		}
	}

	/**
	 * Updates file metadata (filename, description, keywords, attribution).
	 *
	 * Renaming only ever touches this DB column — the physical file keeps
	 * living at `{id}.{ext}` regardless of `filename` (see uploadFile()/
	 * replaceFile()), so a rename is a pure metadata edit, no filesystem or
	 * URL implications.
	 *
	 * PATCH /api/file/{fileId}
	 * Body: { filename?, description?, keywords?, attribution? }
	 *
	 * Response: { status, code }
	 */
	public function updateFile(): void
	{
		// Cheap pre-gate: nothing at all to change anywhere. The per-file rules follow.
		if (!\Auth\Authorization::canOnSomeTable('edit')) {
			$this->returnJson(['status' => 'error', 'code' => 'not_enough_privilege']);
			return;
		}

		$fileId = (int)($this->get['fileId'] ?? 0);
		if (!$fileId) {
			$this->returnJson(['status' => 'error', 'code' => 'parameter_missing']);
			return;
		}

		$rows = $this->db->query("SELECT id, uuid FROM bdus_files WHERE id = ?", [$fileId], 'read');
		if (empty($rows)) {
			$this->returnJson(['status' => 'error', 'code' => 'record_not_found']);
			return;
		}
		if (!$this->fileAccess()->mayChange('update', $fileId)) {
			$this->returnJson(['status' => 'error', 'code' => 'not_enough_privilege']);
			return;
		}
		$uuid = (string) $rows[0]['uuid'];

		if (array_key_exists('filename', $this->post) && trim((string) $this->post['filename']) === '') {
			$this->returnJson(['status' => 'error', 'code' => 'filename_required']);
			return;
		}

		// Every configured field of the files table may be sent (the system ones and any custom
		// field the administrator added), except the ones that belong to the binary: Record\Save
		// drops those, validates the rest, writes it and keeps the history.
		$core = [];
		foreach (\File\Fields::editable($this->cfg) as $name => $type) {
			if (!array_key_exists($name, $this->post)) {
				continue;
			}
			$value = $this->post[$name];
			if ($type === 'boolean') {
				$value = (int) (bool) $value;
			} elseif ($name === 'filename') {
				$value = trim((string) $value);
			}
			$core[$name] = $value;
		}

		if (empty($core)) {
			$this->returnJson(['status' => 'success', 'code' => 'ok_file_updated']);
			return;
		}

		$res = (new \Record\Save($this->db, $this->cfg, $this->access(), $this->log))
			->save(\Auth\FileAccess::TABLE, $fileId, $core, []);

		if (($res['status'] ?? '') === 'success') {
			// Metadata (e.g. attribution) may feed derived versions: they die with their parent
			\Image\Derivative::purgeFile(PROJ_DIR, $uuid);
			$this->returnJson(['status' => 'success', 'code' => 'ok_file_updated']);
			return;
		}

		// A refusal keeps its own code (and the fields that failed validation); a failure to
		// write keeps the code this endpoint always had.
		$code = $res['code'] ?? 'error_file_updated';
		$this->returnJson(array_merge(
			['status' => 'error', 'code' => $code === 'error_saved' ? 'error_file_updated' : $code],
			isset($res['errors']) ? ['errors' => $res['errors']] : []
		));
	}

	/**
	 * Replaces the physical file binary while preserving all metadata.
	 *
	 * POST /api/file/{fileId}/replace
	 * Multipart body: file=<binary>
	 *
	 * Response: { status, code, ext, filename }
	 */
	public function replaceFile(): void
	{
		// Cheap pre-gate: nothing at all to change anywhere. The per-file rules follow.
		if (!\Auth\Authorization::canOnSomeTable('edit')) {
			$this->returnJson(['status' => 'error', 'code' => 'not_enough_privilege']);
			return;
		}

		$fileId = (int)($this->get['fileId'] ?? 0);
		if (!$fileId) {
			$this->returnJson(['status' => 'error', 'code' => 'parameter_missing']);
			return;
		}
		if (!$this->fileAccess()->mayChange('update', $fileId)) {
			$this->returnJson(['status' => 'error', 'code' => 'not_enough_privilege']);
			return;
		}

		if (empty($_FILES['file']) || $_FILES['file']['error'] !== UPLOAD_ERR_OK) {
			$this->returnJson(['status' => 'error', 'code' => 'error_uploading_file']);
			return;
		}

		$rows = $this->db->query("SELECT uuid, ext FROM bdus_files WHERE id = ?", [$fileId], 'read');
		if (empty($rows)) {
			$this->returnJson(['status' => 'error', 'code' => 'record_not_found']);
			return;
		}
		$uuid   = (string) $rows[0]['uuid'];
		$oldExt = (string) $rows[0]['ext'];

		try {
			$original = basename($_FILES['file']['name']);
			$newExt   = strtolower(pathinfo($original, PATHINFO_EXTENSION));
			$newName  = pathinfo($original, PATHINFO_FILENAME);

			// The uuid is kept: replacing the binary does not change the file's identity.
			$newPath  = \File\Store::path(PROJ_DIR, $uuid, $newExt);

			// The binary changes: derived versions die with their parent
			\Image\Derivative::purgeFile(PROJ_DIR, $uuid);

			if (!move_uploaded_file($_FILES['file']['tmp_name'], $newPath)) {
				throw new \RuntimeException('move_uploaded_file failed');
			}

			// Delete old physical file if extension changed
			if ($oldExt !== $newExt) {
				$oldPath = \File\Store::path(PROJ_DIR, $uuid, $oldExt);
				if (file_exists($oldPath)) {
					@unlink($oldPath);
				}
			}

			// Resize / convert format if configured — may change the extension,
			// which bdus_files.ext must follow (see Record::uploadFile() for the
			// same pattern).
			$processed = \Image\Resizer::process($newPath, [
				'maxPx'   => (int) ($this->cfg->get('main.maxImageSize') ?? 0),
				'convert' => (bool) ($this->cfg->get('main.imageConvert') ?? false),
				'format'  => (string) ($this->cfg->get('main.imageFormat') ?? 'webp'),
				'quality' => (int) ($this->cfg->get('main.imageQuality') ?? 85),
				'dpi'     => (int) ($this->cfg->get('main.imageDpi') ?? 72),
			]);
			$newExt = $processed['ext'];

			$this->db->query(
				"UPDATE bdus_files SET ext = ?, filename = ? WHERE id = ?",
				[$newExt, $newName, $fileId],
				'boolean'
			);

			$imageExts = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'avif', 'bmp', 'ico', 'tif', 'tiff', 'svg'];
			$this->returnJson([
				'status'   => 'success',
				'code'     => 'ok_file_replaced',
				'ext'      => $newExt,
				'filename' => $newName,
				'is_image' => in_array($newExt, $imageExts, true),
			]);

		} catch (\Throwable $e) {
			$this->log->error($e);
			$this->returnJson(['status' => 'error', 'code' => 'error_uploading_file', 'detail' => $e->getMessage()]);
		}
	}

	/**
	 * Sends the original binary of a file.
	 *
	 * GET /{app}/api/file/{uuid}
	 *
	 * Needs a signed-in principal (Bearer token, API key, or, for people in a browser, the
	 * session cookie) who may read the file (Auth\FileAccess). Every refusal is a plain 404:
	 * an address that cannot be read looks exactly like one that does not exist.
	 * Supports ETag revalidation; sends only safe-to-display kinds inline (File\Delivery).
	 */
	public function download(): void
	{
		$notFound = static function (): void {
			http_response_code(404);
			header('Content-Type: text/plain; charset=utf-8');
			echo 'Not found';
		};

		try {
			$uuid = strtolower((string) ($this->get['uuid'] ?? ''));
			if (!\File\Store::isUuid($uuid)) {
				$notFound();
				return;
			}

			$rows = $this->db->query('SELECT id, ext, filename FROM bdus_files WHERE uuid = ?', [$uuid], 'read');
			if (!$rows || !$this->fileAccess()->mayRead((int) $rows[0]['id'])) {
				$notFound();
				return;
			}

			$ext  = (string) $rows[0]['ext'];
			$path = \File\Store::path(PROJ_DIR, $uuid, $ext);
			if (!is_file($path)) {
				$notFound();
				return;
			}

			$mtime = (int) filemtime($path);
			$size  = (int) filesize($path);
			$etag  = '"' . dechex($mtime) . '-' . dechex($size) . '"';

			// the preview shows a PDF in a frame, possibly from another origin (see index.php)
			header_remove('X-Frame-Options');
			foreach (\File\Delivery::headers((string) $rows[0]['filename'], $ext) as $name => $value) {
				header($name . ': ' . $value);
			}
			header('ETag: ' . $etag);
			header('Last-Modified: ' . gmdate('D, d M Y H:i:s', $mtime) . ' GMT');

			if (($_SERVER['HTTP_IF_NONE_MATCH'] ?? '') === $etag) {
				http_response_code(304);
				return;
			}

			header('Content-Length: ' . $size);
			\File\Send::file($path);
		} catch (\Throwable $e) {
			$this->log->error($e);
			$notFound();
		}
	}

	/**
	 * Serves a derived (resized) version of an image, creating it on first request.
	 *
	 * GET /{app}/api/file/{preset}/{uuid}.{ext}   — public only for a public preset and a public file.
	 *
	 * Only names that match a defined preset are ever generated, so the set of
	 * possible versions is finite. Every failure (unknown preset, missing file,
	 * extension not matching the preset format, original not processable) is a
	 * plain 404: no fallback to the original.
	 */
	public function serveDerived(): void
	{
		$name = (string) ($this->get['preset'] ?? '');
		$uuid = strtolower((string) ($this->get['uuid'] ?? ''));
		$ext  = strtolower((string) ($this->get['ext'] ?? ''));

		$notFound = static function (): void {
			http_response_code(404);
			header('Content-Type: text/plain; charset=utf-8');
			echo 'Not found';
		};

		try {
			$preset = \Image\Presets::find(
				\Image\Presets::resolve((array) ($this->cfg->get('main.imagePresets') ?? [])),
				$name
			);
			// A disabled preset is not served at all (its definition and cache stay)
			if (!$preset || !\Image\Presets::isEnabled($preset) || !\File\Store::isUuid($uuid)
				|| $ext !== \Image\Presets::extension($preset)) {
				$notFound();
				return;
			}

			$rows = $this->db->query('SELECT id, ext, attribution, public FROM bdus_files WHERE uuid = ?', [$uuid], 'read');
			$src  = $rows ? strtolower((string) $rows[0]['ext']) : '';
			$attribution = $rows ? ($rows[0]['attribution'] ?? null) : null;
			if ($src === '' || !\Image\Derivative::isSupportedSource($src)) {
				$notFound();
				return;
			}

			// Who may be sent it: anyone, when the preset is public AND the file is marked public (the
			// only way an image leaves the system anonymously); otherwise whoever may read the original.
			// Every other case looks exactly like an address that does not exist.
			$anonymousOk = \Image\Presets::isPublic($preset) && (int) ($rows[0]['public'] ?? 0) === 1;
			if (!$anonymousOk
				&& !(\Auth\CurrentUser::isAuthenticated() && $this->fileAccess()->mayRead((int) $rows[0]['id']))) {
				$notFound();
				return;
			}

			$srcPath = \File\Store::path(PROJ_DIR, $uuid, $src);
			if (!is_file($srcPath)) {
				$notFound();
				return;
			}

			$dest = \Image\Derivative::cachePath(PROJ_DIR, $preset['name'], $uuid, $ext);

			// Regenerate when missing or older than the original (safety net for
			// manual replacement outside the app).
			if (!is_file($dest) || filemtime($dest) < filemtime($srcPath)) {
				// A source that failed to process is not retried (nor logged again)
				// until it changes: the marker is purged with the file's other versions.
				$fail = $dest . '.fail';
				if (is_file($fail) && filemtime($fail) >= filemtime($srcPath)) {
					$notFound();
					return;
				}
				try {
					\Image\Derivative::generate($srcPath, $dest, $preset, $attribution);
				} catch (\Throwable $e) {
					@mkdir(dirname($dest), 0775, true);
					@touch($fail);
					throw $e;
				}
				@unlink($fail);
				clearstatcache(true, $dest);
			}

			$mtime = (int) filemtime($dest);
			$size  = (int) filesize($dest);
			$etag  = '"' . dechex($mtime) . '-' . dechex($size) . '"';

			header('ETag: ' . $etag);
			header('Last-Modified: ' . gmdate('D, d M Y H:i:s', $mtime) . ' GMT');
			// A shared cache may keep what anyone may be sent; anything else stays with the one who asked
			header('Cache-Control: ' . ($anonymousOk ? 'public' : 'private') . ', no-cache');
			header('Vary: Authorization, Cookie');

			if (($_SERVER['HTTP_IF_NONE_MATCH'] ?? '') === $etag) {
				http_response_code(304);
				return;
			}

			header('Content-Type: ' . ($ext === 'jpg' ? 'image/jpeg' : 'image/webp'));
			header('Content-Length: ' . $size);
			\File\Send::file($dest);
		} catch (\Throwable $e) {
			$this->log->error($e);
			$notFound();
		}
	}

	/**
	 * Updates the sort order of file_links for a record's file gallery.
	 *
	 * POST ?obj=file_ctrl&method=sortFiles
	 * Body: { order: [ file_link_id, ... ] }   — ordered array of file_links.id
	 *
	 * Response: { status, code }
	 */
	public function sortFiles(): void
	{
		// Cheap pre-gate: nothing at all to change anywhere. The per-file rules follow.
		if (!\Auth\Authorization::canOnSomeTable('edit')) {
			$this->returnJson(['status' => 'error', 'code' => 'not_enough_privilege']);
			return;
		}

		$order = $this->post['order'] ?? [];
		if (!is_array($order) || empty($order)) {
			$this->returnJson(['status' => 'error', 'code' => 'parameter_missing']);
			return;
		}

		// Reordering a gallery changes the record it belongs to: every link must be on a
		// record the principal may change (a link that does not exist is refused too).
		$linkIds = array_values(array_unique(array_map('intval', $order)));
		$marks   = implode(',', array_fill(0, count($linkIds), '?'));
		$links   = $this->db->query(
			"SELECT id, table_name, record_id FROM bdus_file_links WHERE id IN ({$marks})",
			$linkIds,
			'read'
		) ?: [];
		if (count($links) !== count($linkIds)) {
			$this->returnJson(['status' => 'error', 'code' => 'record_not_found']);
			return;
		}
		foreach ($links as $l) {
			if (!$this->mayChange('update', (string) $l['table_name'], (int) $l['record_id'])) {
				$this->returnJson(['status' => 'error', 'code' => 'not_enough_privilege']);
				return;
			}
		}

		$error  = false;
		foreach ($order as $sort => $fileLinkId) {
			$ok = $this->db->query(
				"UPDATE bdus_file_links SET sort = ? WHERE id = ?",
				[(int)$sort, (int)$fileLinkId],
				'boolean'
			);
			if (!$ok) {
				$error = true;
			}
		}

		if ($error) {
			$this->returnJson(['status' => 'error', 'code' => 'error_file_sorting_update']);
		} else {
			$this->returnJson(['status' => 'success', 'code' => 'ok_file_sorting_update']);
		}
	}
}
