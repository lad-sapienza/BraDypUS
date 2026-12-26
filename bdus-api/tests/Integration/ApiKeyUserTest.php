<?php

namespace Tests\Integration;

use Auth\Access;
use Auth\ApiKeyAuth;
use Auth\Authorization;
use Auth\CurrentUser;
use Bdus\Router;
use DB\System\Manage;
use DB\System\Migrations\M069_AddUserToApiKeys;
use Mcp\Context;
use Mcp\Server;
use Tests\Support\BdusTestCase;

/**
 * An API key that belongs to a user (M069) has that user's level, groups and identity,
 * read at every request; `read_only` takes every write away from it.
 */
class ApiKeyUserTest extends BdusTestCase
{
    private const USER = 50;
    private const ROOT = 51;

    private int $group;

    protected function setUp(): void
    {
        $this->setPrivilege(1);
        foreach ([self::USER => 39, self::ROOT => 1] as $id => $level) {
            static::$db->query(
                "INSERT INTO bdus_users (id, name, email, password, privilege) VALUES (?, ?, ?, 'x', ?)",
                [$id, "user{$id}", "u{$id}@example.com", $level], 'boolean'
            );
        }
        $this->group = (int) static::$db->query("INSERT INTO bdus_groups (name) VALUES ('G')", [], 'id');
        foreach (['read', 'create', 'update', 'delete'] as $action) {
            static::$db->query(
                "INSERT INTO bdus_group_rules (group_id, table_name, action) VALUES (?, 'items', ?)",
                [$this->group, $action], 'boolean'
            );
        }
        static::$db->query('INSERT INTO bdus_user_groups (user_id, group_id) VALUES (?, ?)', [self::USER, $this->group], 'boolean');
    }

    protected function tearDown(): void
    {
        foreach (['bdus_api_keys', 'bdus_user_groups', 'bdus_group_rules', 'bdus_groups'] as $tb) {
            static::$db->exec("DELETE FROM {$tb}");
        }
        static::$db->exec('DELETE FROM bdus_users WHERE id >= 50');
        unset($_SERVER['HTTP_AUTHORIZATION']);
        Authorization::setAccessProvider(null);
        $this->setPrivilege(1);
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    private function api(string $method, array $get = [], array $post = []): array
    {
        return $this->callController($this->makeController('Bdus\\Controllers\\Api', $get, $post), $method);
    }

    /** @return array{0: int, 1: string}  [id, plain key] */
    private function create(array $post): array
    {
        $res = $this->api('createKey', [], $post + ['label' => 'phone']);
        $this->assertSame('success', $res['status'], json_encode($res));
        return [(int) $res['id'], $res['key']];
    }

    /** Presents the key like a request would and leaves its principal in charge. */
    private function authenticate(string $plain): bool
    {
        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $plain;
        CurrentUser::set([]);
        $ok = ApiKeyAuth::attempt(static::$db);
        Authorization::setAccessProvider(fn() => $this->access());
        return $ok;
    }

    private function access(): Access
    {
        return Access::forCurrentUser(static::$db, static::$cfg);
    }

    // ── Identity and rights ───────────────────────────────────────────────────

    public function testKeyHasTheUsersIdentityAndGroups(): void
    {
        [$id, $plain] = $this->create(['user_id' => self::USER, 'read_only' => false]);
        $this->assertTrue($this->authenticate($plain));

        $this->assertSame(self::USER, CurrentUser::id());
        $this->assertSame(39, CurrentUser::privilege());
        $this->assertSame($id, CurrentUser::get('key_id'));
        $this->assertTrue(CurrentUser::isApiKey());
        $this->assertTrue(CurrentUser::get('has_groups'));
        foreach (['read', 'create', 'update', 'delete'] as $action) {
            $this->assertTrue($this->access()->can($action, 'items'), $action);
        }
    }

    public function testChangesOfGroupAndLevelApplyAtTheNextRequest(): void
    {
        [, $plain] = $this->create(['user_id' => self::USER, 'read_only' => false]);
        static::$db->exec('DELETE FROM bdus_user_groups');
        $this->assertTrue($this->authenticate($plain));
        $this->assertFalse($this->access()->can('read', 'items'));

        static::$db->exec('UPDATE bdus_users SET privilege = 30 WHERE id = ' . self::USER);
        $this->assertTrue($this->authenticate($plain));
        $this->assertTrue($this->access()->can('read', 'items'));
    }

    public function testPendingOrMissingUserRefusesTheKey(): void
    {
        [, $plain] = $this->create(['user_id' => self::USER]);
        static::$db->exec('UPDATE bdus_users SET privilege = 40 WHERE id = ' . self::USER);
        $this->assertFalse($this->authenticate($plain));

        static::$db->exec('DELETE FROM bdus_users WHERE id = ' . self::USER);
        $this->assertFalse($this->authenticate($plain));
    }

    public function testSuperAdminKeyIsOnlyAdmin(): void
    {
        [, $plain] = $this->create(['user_id' => self::ROOT, 'read_only' => false]);
        $this->assertTrue($this->authenticate($plain));
        $this->assertSame(Authorization::ADM, CurrentUser::privilege());
        $this->assertFalse(Authorization::can('super_admin'));
    }

    public function testStoredRowGivesNothingWithoutTheUserColumns(): void
    {
        [$id] = $this->create(['user_id' => self::USER]);
        $row = static::$db->query('SELECT privilege, group_id FROM bdus_api_keys WHERE id = ?', [$id])[0];
        $this->assertSame(39, (int) $row['privilege']);
        $this->assertNull($row['group_id']);
    }

    // ── Read only ─────────────────────────────────────────────────────────────

    public function testUserKeyIsReadOnlyByDefault(): void
    {
        [, $plain] = $this->create(['user_id' => self::USER]);
        $this->assertTrue($this->authenticate($plain));
        $access = $this->access();

        $this->assertTrue($access->can('read', 'items'));
        foreach (['create', 'update', 'delete'] as $action) {
            $this->assertFalse($access->can($action, 'items'), $action);
            $this->assertFalse($access->canAnyTable($action), $action);
            $this->assertSame('1=0', $access->rowCondition($action, 'items')[0], $action);
        }
        $this->assertFalse(Authorization::can('add_new', table: 'items'));
        $this->assertFalse(Authorization::can('edit', self::USER, 'items'));
    }

    public function testReadOnlyWinsOverAdmin(): void
    {
        [, $plain] = $this->create(['user_id' => self::ROOT]);
        $this->assertTrue($this->authenticate($plain));
        $this->assertFalse($this->access()->can('update', 'items'));
        $this->assertFalse(Authorization::can('admin'));
        $this->assertTrue(Authorization::can('read'));
    }

    public function testRoutesOfAReadOnlyKey(): void
    {
        $this->assertTrue(Router::readOnlyKeyMayReach('Bdus\\Controllers\\Record', 'getRecord', 'read'));
        $this->assertFalse(Router::readOnlyKeyMayReach('Bdus\\Controllers\\Record', 'saveRecord', 'edit'));
        foreach (Router::READ_LEVEL_WRITES as $route) {
            [$ctrl, $method] = explode('::', $route);
            $this->assertSame('read', Router::requiredPrivilege($ctrl, $method), $route);
            $this->assertFalse(Router::readOnlyKeyMayReach($ctrl, $method, 'read'), $route);
        }
    }

    public function testMcpRefusesWriteToolsOfAReadOnlyKey(): void
    {
        [, $plain] = $this->create(['user_id' => self::USER]);
        $this->assertTrue($this->authenticate($plain));
        $context = new Context(
            static::$db, static::$cfg, $this->access(),
            ['enabled' => true, 'write' => true, 'delete' => true, 'guide' => ''],
            static::$log, 'test-signing-key'
        );
        foreach (['records_write', 'records_delete', 'rs_write'] as $tool) {
            [, $body] = (new Server($context))->handle(json_encode([
                'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
                'params'  => ['name' => $tool, 'arguments' => []],
            ]));
            $this->assertSame('key_read_only', $body['result']['structuredContent']['code'], $tool);
        }
    }

    // ── Management ────────────────────────────────────────────────────────────

    public function testKeyWithoutUserIsUnchanged(): void
    {
        [, $plain] = $this->create(['privilege' => 30]);
        $this->assertTrue($this->authenticate($plain));
        $this->assertSame(0, CurrentUser::id());
        $this->assertFalse(CurrentUser::isReadOnly());
    }

    public function testCreationRules(): void
    {
        $code = fn(array $post) => $this->api('createKey', [], $post + ['label' => 'k'])['code'];

        $this->assertSame('user_not_found', $code(['user_id' => 999]));
        $this->assertSame('invalid_for_user_key', $code(['user_id' => self::USER, 'privilege' => 10]));
        $this->assertSame('invalid_for_user_key', $code(['user_id' => self::USER, 'group_id' => $this->group]));

        $this->setPrivilege(10); // an admin cannot sign writes as a super admin
        $this->assertSame('not_enough_privilege', $code(['user_id' => self::ROOT]));
    }

    public function testEditAndList(): void
    {
        [$id] = $this->create(['user_id' => self::USER]);
        $edit = fn(array $post) => $this->api('editKey', ['id' => $id], $post);

        foreach ([['privilege' => 10], ['group_id' => $this->group], ['user_id' => self::ROOT]] as $post) {
            $this->assertSame('invalid_for_user_key', $edit($post)['code'], json_encode($post));
        }
        $res = $edit(['read_only' => false]);
        $this->assertSame('ok_api_key_updated', $res['code'], json_encode($res));
        $this->assertFalse($res['read_only']);

        $key = $this->api('listKeys')['keys'][0];
        $this->assertSame(self::USER, $key['user_id']);
        $this->assertSame('user' . self::USER, $key['user_name']);
        $this->assertFalse($key['read_only']);
    }

    public function testDeletingTheUserRevokesTheirKeys(): void
    {
        [$id] = $this->create(['user_id' => self::USER]);
        $res = $this->callController(
            $this->makeController('Bdus\\Controllers\\User', ['id' => self::USER]), 'deleteOne'
        );
        $this->assertSame('user_deleted', $res['code'], json_encode($res));
        $row = static::$db->query('SELECT revoked_at FROM bdus_api_keys WHERE id = ?', [$id])[0];
        $this->assertNotEmpty($row['revoked_at']);
    }

    public function testKeyCannotTouchItsOwnAccount(): void
    {
        [, $plain] = $this->create(['user_id' => self::ROOT, 'read_only' => false]);
        $this->assertTrue($this->authenticate($plain));

        $save = $this->callController($this->makeController('Bdus\\Controllers\\User', [], [
            'id' => self::ROOT, 'name' => 'x', 'email' => 'x@example.com', 'password' => 'Another_2026!',
        ]), 'saveUserData');
        $this->assertSame('not_enough_privilege', $save['code']);

        $delete = $this->callController(
            $this->makeController('Bdus\\Controllers\\User', ['id' => self::ROOT]), 'deleteOne'
        );
        $this->assertSame('not_enough_privilege', $delete['code']);
    }

    public function testHistoryNamesUserAndKey(): void
    {
        [$id] = $this->create(['user_id' => self::USER]);
        [$bare] = $this->create(['label' => 'script', 'privilege' => 30]);

        $rows = \Record\Authors::add(static::$db, [
            ['userid' => self::USER, 'key_id' => $id],
            ['userid' => 0, 'key_id' => $bare],
            ['userid' => self::USER, 'key_id' => null],
        ]);

        $this->assertSame(
            [['user50 (phone)', false], ['script', true], ['user50', false]],
            array_map(fn($r) => [$r['author'], $r['author_is_key']], $rows)
        );
    }

    public function testMigrationIsIdempotent(): void
    {
        $manage = new Manage(static::$db);
        M069_AddUserToApiKeys::run($manage);
        M069_AddUserToApiKeys::run($manage);
        $this->assertTrue($manage->columnExists('bdus_api_keys', 'user_id'));
        $this->assertTrue($manage->columnExists('bdus_api_keys', 'read_only'));
    }
}
