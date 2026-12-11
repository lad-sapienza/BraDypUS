<?php

namespace Bdus\Controllers;

/**
 * @copyright 2007-2025 Julian Bogdani
 * @license AGPL-3.0; see LICENSE
 * @since Aug 10, 2012
 */

class SearchReplace extends \Bdus\Controller
{
	// ── v5 API endpoints ──────────────────────────────────────────────────────

	/**
	 * GET ?obj=search_replace_ctrl&method=getTableList
	 * Returns all tables the current user can write to.
	 * Response: { tables: [ { name, label } ] }
	 */
	public function getTableList(): void
	{
		if (!\Auth\Authorization::can('admin')) {
			$this->returnJson(['status' => 'error', 'code' => 'not_enough_privilege']);
			return;
		}

		$names  = $this->cfg->get('tables.*.name') ?: [];
		$tables = [];
		foreach ($names as $name) {
			$tables[] = [
				'name'  => $name,
				'label' => $this->cfg->get("tables.$name.label") ?? $name,
			];
		}
		$this->returnJson(["status" => "success", "tables" => $tables]);
	}

	/**
	 * GET ?obj=search_replace_ctrl&method=getFieldList&tb=TABLE
	 * Returns text-like fields for a given table.
	 * Response: { fields: [ { name, label } ] }
	 */
	public function getFieldList(): void
	{
		if (!\Auth\Authorization::can('admin')) {
			$this->returnJson(['status' => 'error', 'code' => 'not_enough_privilege']);
			return;
		}

		$tb = $this->get['tb'] ?? null;
		if (!$tb) {
			$this->returnJson(['status' => 'error', 'code' => 'parameter_missing']);
			return;
		}

		$names  = $this->cfg->get("tables.{$tb}.fields.*.name") ?: [];
		$fields = [];
		foreach ($names as $name) {
			$type = $this->cfg->get("tables.{$tb}.fields.{$name}.type") ?? 'text';
			if (in_array($type, ['text', 'textarea', 'combo_select'], true) && !$this->isLinkField($tb, $name)) {
				$fields[] = [
					'name'  => $name,
					'label' => $this->cfg->get("tables.{$tb}.fields.{$name}.label") ?? $name,
				];
			}
		}
		$this->returnJson(["status" => "success", "fields" => $fields]);
	}

	/**
	 * POST ?obj=search_replace_ctrl&method=doReplace
	 * Executes a bulk REPLACE() on a single field. Admin only.
	 * Body: { tb, fld, search, replace }
	 * Response: { status, code, affected: N }, N being the rows actually changed.
	 *
	 * Every record that changes gets a version with its earlier state, in the same transaction as
	 * the UPDATE: all or nothing. A row of a plugin table is versioned on its parent record.
	 */
	public function doReplace(): void
	{
		if (!\Auth\Authorization::can('admin')) {
			$this->returnJson(['status' => 'error', 'code' => 'not_enough_privilege']);
			return;
		}

		$tb      = $this->post['tb']      ?? null;
		$fld     = $this->post['fld']     ?? null;
		$search  = $this->post['search']  ?? null;
		$replace = $this->post['replace'] ?? '';

		if (!$tb || !$fld || $search === null || $search === '') {
			$this->returnJson(['status' => 'error', 'code' => 'parameter_missing']);
			return;
		}

		// Validate tb and fld against config to prevent SQL injection
		$knownTb  = $this->cfg->get("tables.{$tb}");
		$knownFld = $this->cfg->get("tables.{$tb}.fields.{$fld}");
		if (!$knownTb || !$knownFld) {
			$this->returnJson(['status' => 'error', 'code' => 'not_enough_privilege']);
			return;
		}
		if ($this->isLinkField($tb, $fld)) {
			$this->returnJson(['status' => 'error', 'code' => 'field_not_replaceable']);
			return;
		}

		set_time_limit(0);
		try {
			$this->db->beginTransaction();
			try {
				$affected = $this->replaceKeepingHistory($tb, $fld, (string)$search, (string)$replace);
				$this->db->commit();
			} catch (\Throwable $e) {
				$this->db->rollBack();
				throw $e;
			}
			$this->returnJson([
				'status'   => 'success',
				'code'     => 'ok_search_replace',
				'affected' => $affected,
			]);
		} catch (\Throwable $e) {
			$this->log->error($e);
			$this->returnJson(['status' => 'error', 'code' => 'db_error', 'detail' => $e->getMessage()]);
		}
	}

	/** The columns that identify a row or tie it to its record: history depends on them. */
	private function isLinkField(string $tb, string $fld): bool
	{
		return $fld === 'id' || ($fld === 'id_link' && $this->cfg->get("tables.{$tb}.is_plugin"));
	}

	/** @return int rows changed */
	private function replaceKeepingHistory(string $tb, string $fld, string $search, string $replace): int
	{
		$engine = $this->db->getEngine();
		$lock   = $engine !== 'sqlite' && !$this->cfg->get("tables.{$tb}.is_view");
		$parent = $this->cfg->get("tables.{$tb}.is_plugin") ? $this->cfg->get("tables.{$tb}.plugin_of") : null;

		// Only the rows REPLACE() really changes. Compared byte by byte: a case- or
		// accent-insensitive collation would call a change of case "no change".
		$new     = "REPLACE({$fld}, ?, ?)";
		$differs = match ($engine) {
			'mysql' => "CAST({$new} AS BINARY) <> CAST({$fld} AS BINARY)",
			'pgsql' => "{$new} COLLATE \"C\" <> {$fld}",
			default => "{$new} <> {$fld} COLLATE BINARY",
		};
		$rows = $this->db->query(
			'SELECT id' . ($parent ? ', id_link' : '') . " FROM {$tb} WHERE {$differs}" . ($lock ? ' FOR UPDATE' : ''),
			[$search, $replace],
			'read'
		) ?: [];
		if (!$rows) {
			return 0;
		}
		$ids = array_column($rows, 'id');

		// The records whose history gets the change: these ones, or the parents of plugin rows
		// (a row without a parent has no history).
		$versionTb  = $parent ?: $tb;
		$versionIds = $parent
			? array_values(array_unique(array_filter(array_map('intval', array_column($rows, 'id_link')))))
			: $ids;
		$lockRecords = $engine !== 'sqlite' && !$this->cfg->get("tables.{$versionTb}.is_view");

		$records = [];
		foreach (array_chunk($versionIds, 1000) as $chunk) {
			$states = \Record\Snapshot::read($this->db, $this->cfg, $versionTb, $chunk, $lockRecords);
			foreach ($states as $id => $state) {
				$this->db->saveSnapshot($versionTb, $id, $state, 'update', true);
				$records[] = $id;
			}
		}

		foreach (array_chunk($ids, \Record\Snapshot::CHUNK) as $chunk) {
			$in = implode(', ', array_fill(0, count($chunk), '?'));
			$this->db->query(
				"UPDATE {$tb} SET {$fld} = {$new} WHERE id IN ({$in})",
				[$search, $replace, ...$chunk],
				'boolean'
			);
		}

		// System fields (`auto`), as a save of the record would stamp them.
		if ($stamp = \Config\AutoFields::stamp($this->cfg, $versionTb, false)) {
			$set = implode(', ', array_map(fn($f) => "{$f} = ?", array_keys($stamp)));
			foreach (array_chunk($records, \Record\Snapshot::CHUNK) as $chunk) {
				$in = implode(', ', array_fill(0, count($chunk), '?'));
				$this->db->query(
					"UPDATE {$versionTb} SET {$set} WHERE id IN ({$in})",
					[...array_values($stamp), ...$chunk],
					'boolean'
				);
			}
		}

		return count($ids);
	}

}
