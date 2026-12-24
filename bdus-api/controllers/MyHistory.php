<?php

namespace Bdus\Controllers;

/**
 * @copyright 2007-2022 Julian Bogdani
 * @license AGPL-3.0; see LICENSE
 */

class MyHistory extends \Bdus\Controller
{
  // ── v5 API ────────────────────────────────────────────────────────────────

  /**
   * Returns paginated edit history from the versions table.
   *
   * GET ?obj=myHistory_ctrl&method=getHistory
   *     &page=1&per_page=50&tb=TABLE&user=USER
   *
   * Response: { total: int, data: [{ id, user, author, author_is_key, time, tb, rowid, content, editsql, editvalues }] }
   * `user` filters by user id, or by part of a user name or API key label.
   */
  public function getHistory(): void
  {
    if (!\Auth\Authorization::canOnSomeTable('read')) {
      $this->returnJson(['status' => 'error', 'code' => 'not_enough_privilege']);
      return;
    }

    $vTb     = 'bdus_versions';
    $page    = max(1,   (int)($this->get['page']     ?? 1));
    $perPage = min(200, max(1, (int)($this->get['per_page'] ?? 50)));
    $tb      = trim($this->get['tb']   ?? '');
    $user    = trim($this->get['user'] ?? '');

    $where  = '1=1';
    $values = [];

    if ($tb !== '') {
      $where   .= ' AND tb = ?';
      $values[] = $tb;
    }
    if ($user !== '') {
      [$userSql, $userValues] = \Record\Authors::condition($this->db, $user);
      $where .= $userSql;
      $values = array_merge($values, $userValues);
    }

    // Level Reader and above keep the whole history; below that, only what the groups let them read.
    [$scopeSql, $scopeValues] = \Record\HistoryScope::condition($this->access(), $this->cfg);
    $where .= $scopeSql;
    $values = array_merge($values, $scopeValues);

    try {
      $total = (int)($this->db->query(
        "SELECT count(id) as tot FROM {$vTb} WHERE {$where}",
        $values
      )[0]['tot'] ?? 0);

      $offset = ($page - 1) * $perPage;
      $rows   = $this->db->query(
        "SELECT id, userid AS user, time, tb, rowid, content, editsql, editvalues, key_id
           FROM {$vTb}
          WHERE {$where}
          ORDER BY id DESC
          LIMIT ? OFFSET ?",
        array_merge($values, [$perPage, $offset])
      ) ?: [];

      foreach ($rows as &$row) {
        if ($row['time']) {
          $d = new \DateTime();
          $d->setTimestamp((int)$row['time']);
          $row['time'] = $d->format('Y-m-d H:i:s');
        }
      }

      unset($row);
      $rows = \Record\Authors::add($this->db, $rows, 'user');

      $this->returnJson(["status" => "success", "total" => $total, "data" => $rows]);

    } catch (\Throwable $e) {
      $this->log->error($e);
      $this->returnJson(['status' => 'error', 'code' => 'db_error', 'detail' => $e->getMessage()]);
    }
  }

}
