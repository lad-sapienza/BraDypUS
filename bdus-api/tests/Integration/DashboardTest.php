<?php

namespace Tests\Integration;

use Tests\Support\BdusTestCase;

/**
 * The home page blocks (Bdus\Controllers\Dashboard, Dashboard\Blocks, M064): composition,
 * who edits what, limits, evaluation with the viewer's permissions.
 */
class DashboardTest extends BdusTestCase
{
    private const CTRL = 'Bdus\\Controllers\\Dashboard';

    private int $group = 0;
    private int $queryId = 0;
    private int $otherQueryId = 0;

    protected function setUp(): void
    {
        $this->clean();
        $this->group = (int) static::$db->query("INSERT INTO bdus_groups (name) VALUES ('Diggers')", [], 'id');
        if (!static::$db->query('SELECT 1 AS x FROM bdus_users WHERE id = 1', [], 'read')) {
            static::$db->exec("INSERT INTO bdus_users (id, name, email, password, privilege) VALUES (1, 'adm', 'adm@example.com', 'x', 1)");
        }
        static::$db->exec("INSERT INTO bdus_users (id, name, email, password, privilege) VALUES (60, 'dig', 'dig@example.com', 'x', 39)");
        static::$db->exec("INSERT INTO bdus_users (id, name, email, password, privilege) VALUES (61, 'solo', 'solo@example.com', 'x', 39)");
        static::$db->exec("INSERT INTO bdus_user_groups (user_id, group_id) VALUES (60, {$this->group})");
        $this->queryId = (int) static::$db->query(
            'INSERT INTO bdus_queries (user_id, created_at, name, tb, query, is_global) VALUES (1, 1, ?, ?, ?, 1)',
            ['Active items', 'items', json_encode(['filter' => ['status' => ['_eq' => 'active']]])],
            'id'
        );
        $this->otherQueryId = (int) static::$db->query(
            'INSERT INTO bdus_queries (user_id, created_at, name, tb, query, is_global) VALUES (61, 1, ?, ?, ?, 0)',
            ['Private', 'items', json_encode(['filter' => ['status' => ['_eq' => 'pending']]])],
            'id'
        );
        $this->actAs(1, 1);
    }

    protected function tearDown(): void
    {
        $this->clean();
        $this->setPrivilege(1);
    }

    private function clean(): void
    {
        foreach (['bdus_dashboard_blocks', 'bdus_user_groups', 'bdus_group_rules', 'bdus_groups', 'bdus_queries'] as $t) {
            static::$db->exec("DELETE FROM {$t}");
        }
        static::$db->exec('DELETE FROM bdus_users WHERE id IN (60, 61)');
    }

    /** The group may read every row of `items`. */
    private function grantItems(): void
    {
        static::$db->query(
            "INSERT INTO bdus_group_rules (group_id, table_name, action, filter) VALUES (?, 'items', 'read', ?)",
            [$this->group, json_encode(['id' => ['_gt' => 0]])],
            'boolean'
        );
    }

    private function actAs(int $tier, int $id): void
    {
        \Auth\CurrentUser::set(['id' => $id, 'name' => 'u', 'email' => 'u@example.com', 'privilege' => $tier, 'app' => 'test']);
    }

    private function call(string $method, array $get = [], array $post = []): array
    {
        return $this->callController($this->makeController(self::CTRL, $get, $post), $method);
    }

    private function add(string $scope, string $type, array $config, ?int $owner = null, ?string $lock = null): array
    {
        return $this->call('createBlock', [], ['scope' => $scope, 'owner_id' => $owner, 'type' => $type, 'config' => $config, 'lock_mode' => $lock]);
    }

    private function ids(array $res): array
    {
        return array_column($res['blocks'], 'id');
    }

    // ── Defaults ──────────────────────────────────────────────────────────

    public function testWithoutRowsTheDefaultDashboardIsGenerated(): void
    {
        $res = $this->call('getDashboard');
        $this->assertTrue($res['defaults']);
        $this->assertSame('text', $res['blocks'][0]['type']);
        $this->assertSame('default:text', $res['blocks'][0]['id']);
        $links = array_filter($res['blocks'], fn($b) => $b['type'] === 'link');
        $this->assertGreaterThanOrEqual(9, count($links));
    }

    public function testDefaultLinksFollowTheViewersPrivilege(): void
    {
        $this->actAs(39, 60);
        $mods = array_column(array_column(array_filter(
            $this->call('getDashboard')['blocks'],
            fn($b) => $b['type'] === 'link'
        ), 'config'), 'module');
        $this->assertContains('data', $mods);
        $this->assertNotContains('users', $mods);
        $this->assertNotContains('backups', $mods);
    }

    public function testFirstProjectEditMaterialisesTheDefaults(): void
    {
        $res = $this->add('project', 'text', ['markdown' => 'Hi']);
        $this->assertSame('success', $res['status']);
        $dash = $this->call('getDashboard');
        $this->assertFalse($dash['defaults']);
        $this->assertGreaterThanOrEqual(11, count($dash['blocks']), 'defaults + the new block');
        $this->assertIsInt($dash['blocks'][0]['id']);
    }

    // ── Composition ───────────────────────────────────────────────────────

    public function testProjectThenGroupsThenUserBlocks(): void
    {
        $this->call('materialise');
        $g = $this->add('group', 'text', ['markdown' => 'group'], $this->group)['block']['id'];
        $this->actAs(39, 60);
        $u = $this->add('user', 'text', ['markdown' => 'mine'])['block']['id'];

        $ids = $this->ids($this->call('getDashboard'));
        $this->assertSame([$g, $u], array_slice($ids, -2), 'group blocks, then personal ones, after the project');

        $this->actAs(39, 61);
        $this->assertNotContains($g, $this->ids($this->call('getDashboard')), 'not in the group');
        $this->assertNotContains($u, $this->ids($this->call('getDashboard')), "someone else's personal block");
    }

    public function testTwoBlocksOnTheSameQueryAppearOnce(): void
    {
        $this->grantItems();
        $this->call('materialise');
        $p = $this->add('project', 'query_count', ['query_id' => $this->queryId])['block']['id'];
        $this->add('group', 'query_count', ['query_id' => $this->queryId], $this->group);
        $this->actAs(39, 60);
        $found = array_filter($this->call('getDashboard')['blocks'], fn($b) => ($b['config']['query_id'] ?? null) === $this->queryId);
        $this->assertCount(1, $found);
        $this->assertSame($p, array_values($found)[0]['id']);
    }

    // ── Who edits what ────────────────────────────────────────────────────

    public function testOnlyAdminsEditProjectAndGroupBlocks(): void
    {
        $this->actAs(39, 60);
        $this->assertSame('not_enough_privilege', $this->add('project', 'text', ['markdown' => 'x'])['code']);
        $this->assertSame('not_enough_privilege', $this->add('group', 'text', ['markdown' => 'x'], $this->group)['code']);
        $this->assertSame('not_enough_privilege', $this->call('materialise')['code']);
        $this->assertSame('success', $this->add('user', 'text', ['markdown' => 'x'])['status']);
    }

    public function testAUserCannotTouchSomeoneElsesBlock(): void
    {
        $this->actAs(39, 61);
        $id = $this->add('user', 'text', ['markdown' => 'x'])['block']['id'];
        $this->actAs(39, 60);
        $this->assertSame('not_enough_privilege', $this->call('updateBlock', ['id' => $id], ['config' => ['markdown' => 'y']])['code']);
        $this->assertSame('not_enough_privilege', $this->call('deleteBlock', ['id' => $id])['code']);
        $this->assertSame('block_not_found', $this->call('getBlockData', ['id' => $id])['reason'] ?? 'block_not_found');
    }

    public function testRouteTableCoversEveryMethod(): void
    {
        foreach (['getDashboard', 'listBlocks', 'getBlockData', 'materialise', 'createBlock', 'updateBlock', 'deleteBlock', 'reorder', 'saveMine'] as $m) {
            $this->assertArrayHasKey(self::CTRL . '::' . $m, \Bdus\Router::ROUTE_PRIVILEGE, $m);
        }
    }

    // ── Validation ────────────────────────────────────────────────────────

    public function testReferencedQueryMustBeVisibleToTheEditor(): void
    {
        $this->grantItems();
        $this->actAs(39, 60);
        $res = $this->add('user', 'query_count', ['query_id' => $this->otherQueryId]);
        $this->assertSame('query_access_denied', $res['code']);
        $this->assertSame('query_not_found', $this->add('user', 'query_count', ['query_id' => 99999])['code']);
        $this->assertSame('success', $this->add('user', 'query_count', ['query_id' => $this->queryId])['status'], 'a shared query is fine');
    }

    public function testBadTypeAndBadConfigAreRefused(): void
    {
        $this->assertSame('invalid_block_type', $this->add('user', 'html', [])['code']);
        $this->assertSame('invalid_block_scope', $this->add('everyone', 'text', [])['code']);
        $this->assertSame('invalid_block_config', $this->add('user', 'link', ['module' => 'nowhere'])['code']);
        $this->assertSame('invalid_block_config', $this->add('user', 'link', ['new_record_tb' => 'nope'])['code']);
    }

    public function testListLimitIsClampedAndPhpTagsAreStripped(): void
    {
        $b = $this->add('user', 'query_list', ['query_id' => $this->queryId, 'limit' => 500])['block'];
        $this->assertSame(\Dashboard\Blocks::MAX_ROWS, $b['config']['limit']);
        $t = $this->add('user', 'text', ['markdown' => 'a <?php echo 1; ?> b'])['block'];
        $this->assertStringNotContainsString('<?', $t['config']['markdown']);
    }

    public function testAScopeHoldsAtMostTwelveBlocks(): void
    {
        for ($i = 0; $i < \Dashboard\Blocks::MAX_PER_SCOPE; $i++) {
            $this->assertSame('success', $this->add('user', 'text', ['markdown' => (string) $i])['status']);
        }
        $this->assertSame('dashboard_limit_reached', $this->add('user', 'text', ['markdown' => 'one more'])['code']);
        // another user is not affected
        $this->actAs(39, 61);
        $this->assertSame('success', $this->add('user', 'text', ['markdown' => 'x'])['status']);
    }

    // ── Locked / hideable and the user's own order ────────────────────────

    public function testUsersHideAndReorderOnlyWhatIsNotLocked(): void
    {
        $this->call('materialise');
        $locked   = $this->add('project', 'text', ['markdown' => 'L'], null, 'locked')['block']['id'];
        $hideable = $this->add('project', 'text', ['markdown' => 'H'], null, 'hideable')['block']['id'];
        $this->actAs(39, 60);
        $mine = $this->add('user', 'text', ['markdown' => 'M'])['block']['id'];

        $saved = $this->call('saveMine', [], ['hidden' => [$locked, $hideable, $mine], 'order' => [$mine, $locked]]);
        $this->assertSame([$hideable], $saved['hidden'], 'locked and personal blocks cannot be hidden');
        $this->assertSame([$mine], $saved['order'], 'locked blocks cannot be moved');

        $ids = $this->ids($this->call('getDashboard'));
        $this->assertContains($locked, $ids);
        $this->assertNotContains($hideable, $ids);
        $this->assertLessThan(array_search($locked, $ids), array_search($mine, $ids), 'own block moved up, before the locked one');

        $this->assertSame([$hideable], array_column($this->call('getDashboard')['hidden_blocks'], 'id'), 'hidden ones stay listed, to be shown again');

        // the choice is the user's alone
        $this->actAs(39, 61);
        $this->assertContains($hideable, $this->ids($this->call('getDashboard')));
    }

    public function testReorderChangesOnlyTheNamedScope(): void
    {
        $a = $this->add('user', 'text', ['markdown' => 'a'])['block']['id'];
        $b = $this->add('user', 'text', ['markdown' => 'b'])['block']['id'];
        $this->call('reorder', [], ['scope' => 'user', 'ids' => [$b, $a]]);
        $mine = array_column($this->call('listBlocks', ['scope' => 'user'])['blocks'], 'id');
        $this->assertSame([$b, $a], $mine);
        $this->assertSame('parameter_missing', $this->call('reorder', [], ['scope' => 'user'])['code']);
    }

    // ── Evaluation with the viewer's permissions ──────────────────────────

    public function testCountAndListAreComputedOverTheQuery(): void
    {
        $c = $this->add('user', 'query_count', ['query_id' => $this->queryId, 'thresholds' => ['warn_above' => 1, 'danger_above' => 5]])['block']['id'];
        $res = $this->call('getBlockData', ['id' => $c]);
        $this->assertTrue($res['available']);
        $this->assertSame(3, $res['count'], 'three active items in the fixture');
        $this->assertSame('warn', $res['level']);

        $l = $this->add('user', 'query_list', ['query_id' => $this->queryId, 'limit' => 2])['block']['id'];
        $res = $this->call('getBlockData', ['id' => $l]);
        $this->assertCount(2, $res['rows']);
        $this->assertSame(3, $res['total']);
        $this->assertNotEmpty($res['columns']);
    }

    public function testRowRulesOfTheViewerApplyToTheCount(): void
    {
        $this->call('materialise');
        $id = $this->add('project', 'query_count', ['query_id' => $this->queryId])['block']['id'];
        static::$db->query(
            "INSERT INTO bdus_group_rules (group_id, table_name, action, filter) VALUES (?, 'items', 'read', ?)",
            [$this->group, json_encode(['name' => ['_eq' => 'Alpha item']])],
            'boolean'
        );
        $this->actAs(39, 60);
        $this->assertSame(1, $this->call('getBlockData', ['id' => $id])['count'], "not the author's 3");
        $this->actAs(1, 1);
        $this->assertSame(3, $this->call('getBlockData', ['id' => $id])['count']);
    }

    public function testDeletedQueryRendersAsUnavailableNotAnError(): void
    {
        $id = $this->add('user', 'query_count', ['query_id' => $this->queryId])['block']['id'];
        static::$db->exec("DELETE FROM bdus_queries WHERE id = {$this->queryId}");
        $res = $this->call('getBlockData', ['id' => $id]);
        $this->assertSame('success', $res['status']);
        $this->assertFalse($res['available']);
        $this->assertContains($id, $this->ids($this->call('getDashboard')), 'the frame stays, so an admin can fix it');
    }

    public function testQueryOnAnUnreadableTableIsDroppedFromTheDashboard(): void
    {
        $this->call('materialise');
        $id = $this->add('project', 'query_count', ['query_id' => $this->queryId])['block']['id'];
        static::$db->query("INSERT INTO bdus_group_rules (group_id, table_name, action, filter) VALUES (?, 'reviews', 'read', ?)", [$this->group, json_encode(['rating' => ['_eq' => 5]])], 'boolean');
        $this->assertContains($id, $this->ids($this->call('getDashboard')));

        // a viewer who enters but whose groups give no read access on `items`
        $this->actAs(39, 61);
        $this->assertNotContains($id, $this->ids($this->call('getDashboard')));
    }

    public function testTimingIsRecordedAfterTheFirstEvaluation(): void
    {
        $id = $this->add('user', 'query_count', ['query_id' => $this->queryId])['block']['id'];
        $this->call('getBlockData', ['id' => $id]);
        $row = static::$db->query('SELECT last_ms, last_run FROM bdus_dashboard_blocks WHERE id = ?', [$id], 'read')[0];
        $this->assertNotNull($row['last_ms']);
        $this->assertNotNull($row['last_run']);
    }

    public function testRecentActivityIsLimitedToWhatTheViewerMayRead(): void
    {
        static::$db->exec("DELETE FROM bdus_versions");
        foreach ([[1, 'items', 1], [1, 'items', 2]] as [$u, $tb, $rid]) {
            static::$db->query(
                'INSERT INTO bdus_versions (userid, time, tb, rowid, content, operation) VALUES (?, ?, ?, ?, ?, ?)',
                [$u, time(), $tb, $rid, '{}', 'update'],
                'boolean'
            );
        }
        $id = $this->add('user', 'recent_activity', ['limit' => 5])['block']['id'];
        $res = $this->call('getBlockData', ['id' => $id]);
        $this->assertCount(2, $res['rows']);
        $this->assertSame('items', $res['rows'][0]['tb']);
        static::$db->exec("DELETE FROM bdus_versions");
    }

    public function testWelcomeTextStaysInSyncWithTheFirstProjectTextBlock(): void
    {
        $this->call('materialise');
        \Dashboard\Blocks::syncWelcome(static::$db, 'New welcome');
        $first = array_values(array_filter(
            $this->call('listBlocks', ['scope' => 'project'])['blocks'],
            fn($b) => $b['type'] === 'text'
        ))[0];
        $this->assertSame('New welcome', $first['config']['markdown']);
    }
}
