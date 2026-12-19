<?php

/**
 * @copyright 2007-2026 Julian Bogdani
 * @license AGPL-3.0; see LICENSE
 */

namespace DbAction;

use Config\Config;
use DB\DBInterface;
use SQL\QueryFromRequest;

/**
 * The records a group action runs on: every match of the search the user has open, not just the
 * visible page, among the rows they may read.
 *
 * The search has the shapes the record list takes — `{search_type: all}`,
 * `{search_type: fast, search}`, `{search_type: sqlExpert, querytext, join?}`, `{filter}` — but is
 * read strictly: the list answers the whole table to what it does not understand, an action must
 * refuse it.
 */
class Selection
{
    public function __construct(private readonly DBInterface $db, private readonly Config $cfg) {}

    /**
     * @return array{count: int, ids: int[]} how many records match, and their ids in order
     *         (empty when there are more than $max)
     */
    public function resolve(string $tb, mixed $search, int $max): array
    {
        $request = ['tb' => $tb, 'fields' => ['id' => 'id']] + $this->request($search);
        try {
            $query = new QueryFromRequest($this->db, $this->cfg, $request);
            [$where] = $query->getWhereClause();
            // A filter that compiles to nothing would select the whole table.
            if ($request['type'] === 'filter' && trim($where, " ()") === '1=1') {
                throw new ActionError('invalid_parameters', 'search.filter');
            }
            [$sql, $values] = $query->getQuery(true);
            $count = (int) $this->db->query("SELECT COUNT(DISTINCT id) AS n FROM ({$sql}) AS s", $values, 'read')[0]['n'];
            $rows  = $count > 0 && $count <= $max
                ? $this->db->query("SELECT DISTINCT id FROM ({$sql}) AS s ORDER BY id", $values, 'read')
                : [];
        } catch (ActionError $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw new ActionError('invalid_parameters', 'search');
        }
        return ['count' => $count, 'ids' => array_map(fn($r) => (int) $r['id'], $rows ?: [])];
    }

    /** The QueryFromRequest keys of a search. */
    private function request(mixed $search): array
    {
        if (!is_array($search) || !$search) {
            throw new ActionError('parameter_missing', 'search');
        }
        $keys = array_keys($search);
        $only = fn(array $allowed) => !array_diff($keys, $allowed);
        $text = fn(string $key) => is_string($search[$key] ?? null) && trim($search[$key]) !== '';

        if (array_key_exists('filter', $search)) {
            if ($only(['filter']) && is_array($search['filter']) && $search['filter']) {
                return ['type' => 'filter', 'filter' => $search['filter']];
            }
        } else {
            switch ($search['search_type'] ?? null) {
                case 'all':
                    // the list sends `search: ''` along
                    if ($only(['search_type', 'search']) && !$text('search')) {
                        return ['type' => 'all'];
                    }
                    break;
                case 'fast':
                    if ($only(['search_type', 'search']) && $text('search')) {
                        return ['type' => 'fast', 'string' => $search['search']];
                    }
                    break;
                case 'sqlExpert':
                    if ($only(['search_type', 'querytext', 'join']) && $text('querytext')) {
                        return ['type' => 'sqlExpert', 'querytext' => $search['querytext'], 'join' => (string) ($search['join'] ?? '')];
                    }
                    break;
            }
        }
        throw new ActionError('invalid_parameters', 'search');
    }
}
