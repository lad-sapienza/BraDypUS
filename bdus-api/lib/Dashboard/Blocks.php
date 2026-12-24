<?php

/**
 * @copyright 2007-2026 Julian Bogdani
 * @license AGPL-3.0; see LICENSE
 */

namespace Dashboard;

use Auth\Access;
use Auth\Authorization;
use Auth\CurrentUser;
use Config\Config;
use DB\DBInterface;
use SQL\QueryFromRequest;

/**
 * The blocks of the home page (bdus_dashboard_blocks, M064).
 *
 * A block belongs to the project, to a group or to a user. A user sees: project blocks, then the
 * blocks of every group they belong to, then their own; their personal choices (hidden blocks,
 * their own order) are ONE `override` row. Until an administrator edits the dashboard no project
 * row exists and the default one (welcome text + a link per module) is generated.
 *
 * Every block is evaluated with the VIEWER's permissions: the data go through
 * QueryFromRequest, which applies the group row rules, and a block on a table the viewer cannot
 * read is dropped. Design notes: bdus-docs/guide/usage/dashboard.md and dev/database.md.
 */
final class Blocks
{
    public const SCOPES = ['project', 'group', 'user'];
    public const TYPES  = ['query_list', 'query_count', 'chart', 'recent_activity', 'text', 'link'];
    public const LOCKS  = ['locked', 'hideable'];

    /**
     * At most this many blocks per scope (and owner); this many are shown per user. The plan said 12,
     * but the generated default dashboard alone is 10 rows once an administrator edits the project.
     */
    public const MAX_PER_SCOPE = 20;
    public const MAX_SHOWN     = 30;
    public const MAX_ROWS      = 20;
    public const MAX_TEXT      = 20000;
    /** Evaluations slower than this (ms) get the "slow" badge in the editor. */
    public const SLOW_MS       = 1000;

    /** Modules a `link` block may open → privilege needed to see the link. */
    public const MODULES = [
        'data' => 'enter', 'users' => 'admin', 'config' => 'admin', 'templates' => 'admin',
        'vocabularies' => 'enter', 'backups' => 'admin', 'import' => 'admin', 'history' => 'enter',
        'find-replace' => 'admin', 'charts' => 'enter', 'files' => 'enter',
    ];

    /** The default project dashboard, in order. */
    private const DEFAULT_MODULES = ['data', 'users', 'config', 'templates', 'vocabularies', 'backups', 'import', 'history', 'find-replace'];

    private ?array $groupIds = null;

    public function __construct(
        private readonly DBInterface $db,
        private readonly Config $cfg,
        private readonly Access $access,
    ) {}

    // ── Read ──────────────────────────────────────────────────────────────────

    /**
     * The dashboard of the current user, without data.
     *
     * @return array{defaults: bool, blocks: list<array>, hidden: list<int>, order: list<int>}
     */
    public function compose(): array
    {
        $project = $this->rows('project', null);
        $defaults = $project === [];
        $list = $defaults ? $this->defaultBlocks() : array_map($this->hydrate(...), $project);

        foreach ($this->groupIdsOfUser() as $gid) {
            foreach ($this->rows('group', $gid) as $row) {
                $list[] = $this->hydrate($row);
            }
        }
        foreach ($this->rows('user', CurrentUser::id()) as $row) {
            $list[] = $this->hydrate($row);
        }

        $override = $this->override();
        $list = $this->unique($list);
        $list = array_values(array_filter($list, fn(array $b) => $this->visibleToViewer($b)));
        $hiddenBlocks = array_values(array_filter($list, fn(array $b) => $this->isHidden($b, $override)));
        $list = $this->applyOverride($list, $override);

        $canEditProject = Authorization::can('admin');
        foreach ($list as &$b) {
            $b['editable'] = match ($b['scope']) {
                'user'  => true,
                default => $canEditProject,
            };
        }
        unset($b);

        return [
            'defaults' => $defaults,
            'blocks'   => array_slice($list, 0, self::MAX_SHOWN),
            'hidden_blocks' => $hiddenBlocks,
            'hidden'   => $override['hidden'],
            'order'    => $override['order'],
            'limits'   => ['per_scope' => self::MAX_PER_SCOPE, 'shown' => self::MAX_SHOWN, 'slow_ms' => self::SLOW_MS],
        ];
    }

    /**
     * The blocks of one scope, for the editor (hidden or not).
     *
     * @return list<array>
     */
    public function listScope(string $scope, ?int $ownerId): array
    {
        $this->assertScope($scope);
        $this->assertCanEdit($scope, $ownerId);
        if ($scope === 'project' && $this->rows('project', null) === []) {
            return $this->defaultBlocks();
        }
        return array_map($this->hydrate(...), $this->rows($scope, $this->owner($scope, $ownerId)));
    }

    /** Evaluates one block with the viewer's permissions. */
    public function data(int $id): array
    {
        $row = $this->find($id);
        if (!$row || $row['type'] === 'override' || !$this->isVisibleBlock($row)) {
            return ['available' => false, 'reason' => 'block_not_found'];
        }
        $block = $this->hydrate($row);

        $t0 = microtime(true);
        try {
            $out = $this->evaluate($block);
        } catch (\Throwable) {
            $out = ['available' => false, 'reason' => 'block_error'];
        }
        $ms = (int) round((microtime(true) - $t0) * 1000);

        if (in_array($block['type'], ['query_list', 'query_count', 'recent_activity'], true) && ($out['available'] ?? false)) {
            $this->recordTiming($id, $ms);
        }
        return $out;
    }

    // ── Write ─────────────────────────────────────────────────────────────────

    /** Turns the generated default dashboard into rows (once; nothing happens if rows exist). */
    public function materialise(): void
    {
        $this->assertCanEdit('project', null);
        if ($this->rows('project', null) !== []) {
            return;
        }
        foreach ($this->defaultBlocks() as $i => $b) {
            $this->insert('project', null, $b['type'], $b['config'], $i + 1, 'hideable');
        }
    }

    /** @return array the stored block */
    public function create(string $scope, ?int $ownerId, string $type, mixed $config, ?string $lock = null): array
    {
        $this->assertScope($scope);
        $ownerId = $this->owner($scope, $ownerId);
        $this->assertCanEdit($scope, $ownerId);
        $config = $this->validate($type, $config);
        if ($scope === 'project') {
            $this->materialise();
        }
        if (count($this->rows($scope, $ownerId)) >= self::MAX_PER_SCOPE) {
            throw new BlockError('dashboard_limit_reached', (string) self::MAX_PER_SCOPE);
        }
        $pos = (int) ($this->db->query(
            'SELECT MAX(position) AS m FROM bdus_dashboard_blocks WHERE scope = ? AND '
                . ($ownerId === null ? 'owner_id IS NULL' : 'owner_id = ?'),
            $ownerId === null ? [$scope] : [$scope, $ownerId],
            'read'
        )[0]['m'] ?? 0) + 1;
        $id = $this->insert($scope, $ownerId, $type, $config, $pos, $scope === 'user' ? null : $this->lock($lock));
        return $this->hydrate($this->find($id));
    }

    /** @return array|null the stored block, null when it does not exist */
    public function update(int $id, mixed $config, ?string $lock = null): ?array
    {
        $row = $this->find($id);
        if (!$row || $row['type'] === 'override') {
            return null;
        }
        $this->assertCanEdit($row['scope'], $row['owner_id'] === null ? null : (int) $row['owner_id'], $row);
        $config = $this->validate($row['type'], $config);
        $set = ['config' => json_encode($config, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'last_ms' => null, 'last_run' => null];
        if ($lock !== null && $row['scope'] !== 'user') {
            $set['lock_mode'] = $this->lock($lock);
        }
        $this->updateRow($id, $set);
        return $this->hydrate($this->find($id));
    }

    public function delete(int $id): bool
    {
        $row = $this->find($id);
        if (!$row || $row['type'] === 'override') {
            return false;
        }
        $this->assertCanEdit($row['scope'], $row['owner_id'] === null ? null : (int) $row['owner_id'], $row);
        $this->db->query('DELETE FROM bdus_dashboard_blocks WHERE id = ?', [$id], 'boolean');
        return true;
    }

    /** The listed blocks of a scope come first, in that order. Never touches other scopes' rows. */
    public function reorder(string $scope, ?int $ownerId, array $ids): void
    {
        $this->assertScope($scope);
        $ownerId = $this->owner($scope, $ownerId);
        $this->assertCanEdit($scope, $ownerId);
        $own = array_column($this->rows($scope, $ownerId), 'id');
        $own = array_map('intval', $own);
        $pos = 1;
        foreach ($ids as $id) {
            if (in_array((int) $id, $own, true)) {
                $this->updateRow((int) $id, ['position' => $pos++]);
            }
        }
        foreach ($own as $id) {
            if (!in_array($id, array_map('intval', $ids), true)) {
                $this->updateRow($id, ['position' => $pos++]);
            }
        }
    }

    /**
     * The user's own choices: which `hideable` blocks they hide and the order they prefer.
     * Locked blocks can be neither hidden nor moved; ids of blocks the user cannot see are ignored.
     */
    public function saveOverride(array $hidden, array $order): array
    {
        $seen = [];
        foreach ($this->compose()['blocks'] as $b) {
            $seen[(int) $b['id']] = $b;
        }
        $hidden = array_values(array_unique(array_filter(
            array_map('intval', $hidden),
            fn(int $id) => isset($seen[$id]) && $seen[$id]['scope'] !== 'user' && $seen[$id]['lock_mode'] !== 'locked'
        )));
        $order = array_values(array_unique(array_filter(
            array_map('intval', $order),
            fn(int $id) => isset($seen[$id]) && $seen[$id]['lock_mode'] !== 'locked'
        )));
        $config = json_encode(['hidden' => $hidden, 'order' => $order]);

        $uid = CurrentUser::id();
        $row = $this->db->query(
            "SELECT id FROM bdus_dashboard_blocks WHERE scope = 'user' AND owner_id = ? AND type = 'override'",
            [$uid],
            'read'
        )[0] ?? null;
        if ($row) {
            $this->updateRow((int) $row['id'], ['config' => $config]);
        } else {
            $this->db->query(
                'INSERT INTO bdus_dashboard_blocks (scope, owner_id, type, config, position, created_by, created_at) VALUES (?, ?, ?, ?, 0, ?, ?)',
                ['user', $uid, 'override', $config, $uid, time()],
                'id'
            );
        }
        return ['hidden' => $hidden, 'order' => $order];
    }

    // ── Validation ────────────────────────────────────────────────────────────

    /**
     * @return array the normalised config
     * @throws BlockError
     */
    public function validate(string $type, mixed $config): array
    {
        if (!in_array($type, self::TYPES, true)) {
            throw new BlockError('invalid_block_type');
        }
        if (!is_array($config)) {
            $config = [];
        }
        $out = [];
        if (isset($config['title']) && is_string($config['title']) && trim($config['title']) !== '') {
            $out['title'] = mb_substr(trim($config['title']), 0, 100);
        }

        switch ($type) {
            case 'query_list':
            case 'query_count':
                $q = $this->requireSavedQuery($config['query_id'] ?? null);
                $out['query_id'] = (int) $q['id'];
                if ($type === 'query_list') {
                    $out['limit'] = min(self::MAX_ROWS, max(1, (int) ($config['limit'] ?? 10)));
                    if (!empty($config['columns']) && is_array($config['columns'])) {
                        $known = $this->cfg->get("tables.{$q['tb']}.fields.*") ?? [];
                        $cols = array_values(array_filter(
                            array_map('strval', $config['columns']),
                            fn(string $c) => isset($known[$c])
                        ));
                        if ($cols) {
                            $out['columns'] = $cols;
                        }
                    }
                } else {
                    $t = is_array($config['thresholds'] ?? null) ? $config['thresholds'] : [];
                    foreach (['warn_above', 'danger_above'] as $k) {
                        if (isset($t[$k]) && is_numeric($t[$k])) {
                            $out['thresholds'][$k] = $t[$k] + 0;
                        }
                    }
                }
                break;

            case 'chart':
                $c = $this->requireChart($config['chart_id'] ?? null);
                $out['chart_id'] = (int) $c['id'];
                break;

            case 'recent_activity':
                $out['scope'] = ($config['scope'] ?? 'all') === 'mine' ? 'mine' : 'all';
                $out['limit'] = min(self::MAX_ROWS, max(1, (int) ($config['limit'] ?? 10)));
                if (!empty($config['tables']) && is_array($config['tables'])) {
                    $known = array_map('strval', $this->cfg->get('tables.*.name') ?: []);
                    $out['tables'] = array_values(array_intersect(array_map('strval', $config['tables']), $known));
                }
                break;

            case 'text':
                $md = (string) ($config['markdown'] ?? '');
                if (mb_strlen($md) > self::MAX_TEXT) {
                    throw new BlockError('dashboard_text_too_long', (string) self::MAX_TEXT);
                }
                // HTML is allowed in Markdown, PHP is not (same rule as the welcome text).
                $out['markdown'] = str_replace(['<?php', '<?', '?>'], '', $md);
                break;

            case 'link':
                if (!empty($config['new_record_tb'])) {
                    $tb = (string) $config['new_record_tb'];
                    if (!in_array($tb, array_map('strval', $this->cfg->get('tables.*.name') ?: []), true)) {
                        throw new BlockError('invalid_block_config', 'new_record_tb');
                    }
                    $out['new_record_tb'] = $tb;
                } elseif (isset($config['module']) && isset(self::MODULES[$config['module']])) {
                    $out['module'] = $config['module'];
                } else {
                    throw new BlockError('invalid_block_config', 'module');
                }
                break;
        }
        return $out;
    }

    // ── Evaluation ────────────────────────────────────────────────────────────

    private function evaluate(array $block): array
    {
        $cfg = $block['config'];
        switch ($block['type']) {
            case 'text':
            case 'link':
                return ['available' => true];

            case 'chart':
                $chart = $this->db->query('SELECT id, name, definition FROM bdus_charts WHERE id = ?', [(int) ($cfg['chart_id'] ?? 0)], 'read')[0] ?? null;
                if (!$chart) {
                    return ['available' => false, 'reason' => 'object_not_available'];
                }
                $def = json_decode((string) $chart['definition'], true);
                if (!is_array($def) || !Authorization::can('read', table: $def['tb'] ?? null)) {
                    return ['available' => false, 'reason' => 'object_not_available'];
                }
                // The client draws it through POST /api/chart/data, which applies the viewer's permissions.
                return ['available' => true, 'name' => $chart['name'], 'chart_id' => (int) $chart['id'], 'definition' => $def];

            case 'query_list':
            case 'query_count':
                $q = $this->db->query('SELECT id, name, tb, query FROM bdus_queries WHERE id = ?', [(int) ($cfg['query_id'] ?? 0)], 'read')[0] ?? null;
                if (!$q || !Authorization::can('read', table: $q['tb'])) {
                    return ['available' => false, 'reason' => 'object_not_available'];
                }
                $payload = json_decode((string) $q['query'], true);
                $req = $this->requestFromSaved($q['tb'], is_array($payload) ? $payload : []);
                $tbLabel = $this->cfg->get("tables.{$q['tb']}.label") ?: $q['tb'];

                if ($block['type'] === 'query_count') {
                    $total = (new QueryFromRequest($this->db, $this->cfg, $req))->getTotal();
                    $th = $cfg['thresholds'] ?? [];
                    $level = 'ok';
                    if (isset($th['danger_above']) && $total > $th['danger_above']) {
                        $level = 'danger';
                    } elseif (isset($th['warn_above']) && $total > $th['warn_above']) {
                        $level = 'warn';
                    }
                    return ['available' => true, 'name' => $q['name'], 'tb' => $q['tb'], 'tb_label' => $tbLabel, 'count' => $total, 'level' => $level, 'query_id' => (int) $q['id'], 'search' => $payload];
                }

                $fields = !empty($cfg['columns']) ? $cfg['columns'] : false;
                $qfr = new QueryFromRequest($this->db, $this->cfg, $req + ['fields' => $fields], true, true);
                if (!empty($payload['sort_field'])) {
                    $qfr->setOrder($payload['sort_field'], $payload['sort_dir'] ?? 'asc');
                }
                $qfr->setLimit(0, (int) ($cfg['limit'] ?? 10));
                $rows = $qfr->getResults();
                $columns = [];
                foreach (array_keys($rows[0] ?? $qfr->getFields() ?: []) as $name) {
                    if ($name === 'id' || str_starts_with((string) $name, '@')) {
                        continue;
                    }
                    $columns[] = ['name' => $name, 'label' => $this->cfg->get("tables.{$q['tb']}.fields.{$name}.label") ?: $name];
                }
                return [
                    'available' => true, 'name' => $q['name'], 'tb' => $q['tb'], 'tb_label' => $tbLabel,
                    'query_id' => (int) $q['id'], 'search' => $payload, 'columns' => $columns, 'rows' => $rows,
                    'total' => (new QueryFromRequest($this->db, $this->cfg, $req))->getTotal(),
                ];

            case 'recent_activity':
                [$scopeSql, $values] = \Record\HistoryScope::condition($this->access, $this->cfg);
                $where = '1=1' . $scopeSql;
                if (($cfg['scope'] ?? 'all') === 'mine') {
                    $where .= ' AND userid = ?';
                    $values[] = CurrentUser::id();
                }
                if (!empty($cfg['tables'])) {
                    $where .= ' AND tb IN (' . implode(',', array_fill(0, count($cfg['tables']), '?')) . ')';
                    $values = array_merge($values, $cfg['tables']);
                }
                $values[] = (int) ($cfg['limit'] ?? 10);
                $rows = $this->db->query(
                    "SELECT id, userid, key_id, time, tb, rowid, operation FROM bdus_versions WHERE {$where} ORDER BY id DESC LIMIT ?",
                    $values,
                    'read'
                ) ?: [];
                $rows = \Record\Authors::add($this->db, $rows);
                foreach ($rows as &$r) {
                    $r['user']        = $r['author'];
                    $r['user_is_key'] = $r['author_is_key'];
                    $r['tb_label']    = $this->cfg->get("tables.{$r['tb']}.label") ?: $r['tb'];
                    $r['time']        = (int) $r['time'];
                    unset($r['userid'], $r['key_id'], $r['author'], $r['author_is_key']);
                }
                unset($r);
                return ['available' => true, 'rows' => $rows];
        }
        return ['available' => false, 'reason' => 'block_error'];
    }

    /** A saved search payload as the request QueryFromRequest takes. */
    private function requestFromSaved(string $tb, array $payload): array
    {
        $req = ['tb' => $tb, 'type' => 'all'];
        if (!empty($payload['filter']) && is_array($payload['filter'])) {
            $req['type']   = 'filter';
            $req['filter'] = $payload['filter'];
        } elseif (($payload['search_type'] ?? '') === 'fast' && trim((string) ($payload['search'] ?? '')) !== '') {
            $req['type']   = 'fast';
            $req['string'] = (string) $payload['search'];
        } elseif (($payload['search_type'] ?? '') === 'sqlExpert') {
            $req['type']      = 'sqlExpert';
            $req['querytext'] = $payload['querytext'] ?? '';
            $req['join']      = $payload['join'] ?? '';
        }
        return $req;
    }

    // ── Visibility ────────────────────────────────────────────────────────────

    /** Is the block meant for the current viewer (scope/owner)? */
    private function isVisibleBlock(array $row): bool
    {
        return match ($row['scope']) {
            'project' => true,
            'group'   => in_array((int) $row['owner_id'], $this->groupIdsOfUser(), true),
            'user'    => (int) $row['owner_id'] === CurrentUser::id(),
            default   => false,
        };
    }

    /** A block on a table the viewer cannot read, or a link they could not use, is dropped silently. */
    private function visibleToViewer(array $b): bool
    {
        $cfg = $b['config'];
        switch ($b['type']) {
            case 'query_list':
            case 'query_count':
                $tb = $this->db->query('SELECT tb FROM bdus_queries WHERE id = ?', [(int) ($cfg['query_id'] ?? 0)], 'read')[0]['tb'] ?? null;
                return $tb === null || Authorization::can('read', table: $tb);
            case 'chart':
                $def = $this->db->query('SELECT definition FROM bdus_charts WHERE id = ?', [(int) ($cfg['chart_id'] ?? 0)], 'read')[0]['definition'] ?? null;
                $tb = is_string($def) ? (json_decode($def, true)['tb'] ?? null) : null;
                return $tb === null || Authorization::can('read', table: $tb);
            case 'link':
                if (!empty($cfg['new_record_tb'])) {
                    return Authorization::can('add_new', table: $cfg['new_record_tb']);
                }
                return Authorization::can(self::MODULES[$cfg['module'] ?? ''] ?? 'super_admin');
        }
        return true;
    }

    /** Two blocks that point at the same saved object appear once (the first wins). */
    private function unique(array $list): array
    {
        $seen = [];
        $out  = [];
        foreach ($list as $b) {
            $key = match ($b['type']) {
                'query_list', 'query_count' => $b['type'] . ':q' . ($b['config']['query_id'] ?? ''),
                'chart'                     => 'chart:c' . ($b['config']['chart_id'] ?? ''),
                default                     => null,
            };
            if ($key !== null) {
                if (isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;
            }
            $out[] = $b;
        }
        return $out;
    }

    /**
     * Hides the blocks the user hid (never a locked one) and moves the non-locked ones into the
     * user's order. Locked blocks keep their place; the others fill the remaining slots.
     */
    private function applyOverride(array $list, array $override): array
    {
        $list = array_values(array_filter($list, fn(array $b) => !$this->isHidden($b, $override)));
        if (!$override['order']) {
            return $list;
        }
        $slots = [];
        $free  = [];
        foreach ($list as $i => $b) {
            if ($b['lock_mode'] !== 'locked') {
                $slots[] = $i;
                $free[]  = $b;
            }
        }
        $rank = array_flip($override['order']);
        usort($free, function (array $a, array $b) use ($rank) {
            $ra = $rank[$a['id']] ?? PHP_INT_MAX;
            $rb = $rank[$b['id']] ?? PHP_INT_MAX;
            return $ra <=> $rb;   // usort is stable since PHP 8.0: unlisted blocks keep their default order
        });
        foreach ($slots as $k => $i) {
            $list[$i] = $free[$k];
        }
        return $list;
    }

    private function isHidden(array $b, array $override): bool
    {
        return in_array($b['id'], $override['hidden'], true) && $b['scope'] !== 'user' && $b['lock_mode'] !== 'locked';
    }

    // ── Defaults ──────────────────────────────────────────────────────────────

    /** The dashboard of an application nobody has edited: welcome text + one link per module. */
    private function defaultBlocks(): array
    {
        $blocks = [[
            'id' => 'default:text', 'scope' => 'project', 'owner_id' => null, 'type' => 'text',
            'config' => ['markdown' => $this->welcome()], 'position' => 0, 'lock_mode' => 'hideable',
            'last_ms' => null, 'default' => true,
        ]];
        foreach (self::DEFAULT_MODULES as $i => $m) {
            $blocks[] = [
                'id' => 'default:' . $m, 'scope' => 'project', 'owner_id' => null, 'type' => 'link',
                'config' => ['module' => $m], 'position' => $i + 1, 'lock_mode' => 'hideable',
                'last_ms' => null, 'default' => true,
            ];
        }
        return $blocks;
    }

    private function welcome(): string
    {
        try {
            return \Config\AppSettings::isAvailable($this->db) ? (string) \Config\AppSettings::getWelcome($this->db) : '';
        } catch (\Throwable) {
            return '';
        }
    }

    /** Keeps the first project text block in step with PUT /api/welcome (called by FrontpageEditor). */
    public static function syncWelcome(DBInterface $db, string $content): void
    {
        try {
            $row = $db->query(
                "SELECT id FROM bdus_dashboard_blocks WHERE scope = 'project' AND type = 'text' ORDER BY position, id LIMIT 1",
                [],
                'read'
            )[0] ?? null;
            if ($row) {
                $db->query(
                    'UPDATE bdus_dashboard_blocks SET config = ? WHERE id = ?',
                    [json_encode(['markdown' => $content], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), (int) $row['id']],
                    'boolean'
                );
            }
        } catch (\Throwable) {
            // M064 not applied yet: the welcome text alone is still saved
        }
    }

    // ── Storage helpers ───────────────────────────────────────────────────────

    private function rows(string $scope, ?int $ownerId): array
    {
        try {
            return $this->db->query(
                "SELECT * FROM bdus_dashboard_blocks WHERE scope = ? AND type <> 'override' AND "
                    . ($ownerId === null ? 'owner_id IS NULL' : 'owner_id = ?') . ' ORDER BY position, id',
                $ownerId === null ? [$scope] : [$scope, $ownerId],
                'read'
            ) ?: [];
        } catch (\Throwable) {
            return [];   // M064 pending: the default dashboard is shown
        }
    }

    private function find(int $id): ?array
    {
        return $this->db->query('SELECT * FROM bdus_dashboard_blocks WHERE id = ?', [$id], 'read')[0] ?? null;
    }

    private function hydrate(array $row): array
    {
        $config = json_decode((string) ($row['config'] ?? ''), true);
        return [
            'id'        => (int) $row['id'],
            'scope'     => $row['scope'],
            'owner_id'  => $row['owner_id'] === null ? null : (int) $row['owner_id'],
            'type'      => $row['type'],
            'config'    => is_array($config) ? $config : [],
            'position'  => (int) ($row['position'] ?? 0),
            'lock_mode' => $row['scope'] === 'user' ? null : ($row['lock_mode'] ?: 'hideable'),
            'last_ms'   => $row['last_ms'] === null ? null : (int) $row['last_ms'],
            'slow'      => $row['last_ms'] !== null && (int) $row['last_ms'] > self::SLOW_MS,
        ];
    }

    /** @return array{hidden: list<int>, order: list<int>} */
    private function override(): array
    {
        try {
            $row = $this->db->query(
                "SELECT config FROM bdus_dashboard_blocks WHERE scope = 'user' AND owner_id = ? AND type = 'override'",
                [CurrentUser::id()],
                'read'
            )[0] ?? null;
        } catch (\Throwable) {
            $row = null;
        }
        $c = $row ? json_decode((string) $row['config'], true) : null;
        return [
            'hidden' => array_map('intval', is_array($c['hidden'] ?? null) ? $c['hidden'] : []),
            'order'  => array_map('intval', is_array($c['order'] ?? null) ? $c['order'] : []),
        ];
    }

    private function insert(string $scope, ?int $ownerId, string $type, array $config, int $pos, ?string $lock): int
    {
        return (int) $this->db->query(
            'INSERT INTO bdus_dashboard_blocks (scope, owner_id, type, config, position, lock_mode, created_by, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
            [$scope, $ownerId, $type, json_encode($config, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $pos, $lock, CurrentUser::id(), time()],
            'id'
        );
    }

    private function updateRow(int $id, array $set): void
    {
        $cols = implode(', ', array_map(fn($c) => "{$c} = ?", array_keys($set)));
        $this->db->query("UPDATE bdus_dashboard_blocks SET {$cols} WHERE id = ?", [...array_values($set), $id], 'boolean');
    }

    private function recordTiming(int $id, int $ms): void
    {
        try {
            $this->updateRow($id, ['last_ms' => $ms, 'last_run' => time()]);
        } catch (\Throwable) {
            // timing is informative only
        }
    }

    private function lock(?string $lock): string
    {
        return in_array($lock, self::LOCKS, true) ? $lock : 'hideable';
    }

    /** @return int[] */
    private function groupIdsOfUser(): array
    {
        return $this->groupIds ??= array_map('intval', array_column($this->db->query(
            'SELECT group_id FROM bdus_user_groups WHERE user_id = ?',
            [CurrentUser::id()],
            'read'
        ) ?: [], 'group_id'));
    }

    // ── Rules ─────────────────────────────────────────────────────────────────

    private function assertScope(string $scope): void
    {
        if (!in_array($scope, self::SCOPES, true)) {
            throw new BlockError('invalid_block_scope');
        }
    }

    /** The owner a scope implies: nobody for the project, the current user for `user`, a given group for `group`. */
    private function owner(string $scope, ?int $ownerId): ?int
    {
        return match ($scope) {
            'project' => null,
            'user'    => CurrentUser::id(),
            'group'   => $ownerId ?: throw new BlockError('parameter_missing', 'owner_id'),
        };
    }

    /**
     * Administrators edit `project` and `group` blocks; anyone who may enter edits their own.
     *
     * @throws BlockError not_enough_privilege
     */
    private function assertCanEdit(string $scope, ?int $ownerId, ?array $row = null): void
    {
        $ok = $scope === 'user'
            ? Authorization::can('enter') && ($row === null || (int) $row['owner_id'] === CurrentUser::id())
            : Authorization::can('admin');
        if (!$ok) {
            throw new BlockError('not_enough_privilege');
        }
        if ($scope === 'group' && $ownerId !== null
            && !$this->db->query('SELECT 1 AS x FROM bdus_groups WHERE id = ?', [$ownerId], 'read')) {
            throw new BlockError('group_not_found');
        }
    }

    /** A saved query the editor may point a block at: their own, a shared one, or any for a super admin. */
    private function requireSavedQuery(mixed $id): array
    {
        $q = is_numeric($id) ? ($this->db->query('SELECT id, user_id, tb, is_global FROM bdus_queries WHERE id = ?', [(int) $id], 'read')[0] ?? null) : null;
        if (!$q) {
            throw new BlockError('query_not_found');
        }
        if ((int) $q['user_id'] !== CurrentUser::id() && !(int) $q['is_global'] && !Authorization::can('super_admin')) {
            throw new BlockError('query_access_denied');
        }
        if (!Authorization::can('read', table: $q['tb'])) {
            throw new BlockError('not_enough_privilege');
        }
        return $q;
    }

    private function requireChart(mixed $id): array
    {
        $c = is_numeric($id) ? ($this->db->query('SELECT id, user_id, definition, is_global FROM bdus_charts WHERE id = ?', [(int) $id], 'read')[0] ?? null) : null;
        if (!$c) {
            throw new BlockError('chart_not_found');
        }
        if ((int) $c['user_id'] !== CurrentUser::id() && !(int) $c['is_global'] && !Authorization::can('super_admin')) {
            throw new BlockError('chart_access_denied');
        }
        $tb = json_decode((string) $c['definition'], true)['tb'] ?? null;
        if ($tb !== null && !Authorization::can('read', table: $tb)) {
            throw new BlockError('not_enough_privilege');
        }
        return $c;
    }
}
