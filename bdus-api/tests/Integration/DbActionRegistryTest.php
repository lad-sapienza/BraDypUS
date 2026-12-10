<?php

namespace Tests\Integration;

use Config\ToDB;
use DbAction\ActionError;
use DbAction\FunctionCatalog;
use DbAction\Registry;
use Tests\Support\BdusTestCase;

/**
 * Registration of database actions (DbAction\Registry, Bdus\Controllers\DbActions, M066). The
 * catalogue is stubbed here (SQLite has no functions); DbActionCatalogTest reads a real one.
 */
class DbActionRegistryTest extends BdusTestCase
{
    private const CTRL = 'Bdus\\Controllers\\DbActions';

    protected function setUp(): void
    {
        static::$db->exec('DELETE FROM bdus_db_actions');
        $this->setPrivilege(1);
    }

    protected function tearDown(): void
    {
        $this->setPrivilege(1);
    }

    /** A registry whose database has `assign_to` (group) and `revert` (record). */
    private function registry(array $functions = ['assign_to' => 'group', 'revert' => 'record']): Registry
    {
        $catalog = $this->createStub(FunctionCatalog::class);
        $catalog->method('supported')->willReturn(true);
        $catalog->method('check')->willReturnCallback(fn(string $name, string $scope) => match (true) {
            !isset($functions[$name])     => 'function_missing',
            $functions[$name] !== $scope  => 'bad_signature',
            default                       => 'ok',
        });
        return new Registry(static::$db, static::$cfg, $catalog);
    }

    private function input(array $over = []): array
    {
        return $over + ['fn' => 'assign_to', 'label' => 'Assign', 'tb' => 'items', 'scope' => 'group'];
    }

    private function assertRefused(string $code, ?string $detail, array $input): void
    {
        try {
            $this->registry()->create($input);
            $this->fail("expected {$code}");
        } catch (ActionError $e) {
            $this->assertSame($code, $e->errorCode);
            if ($detail !== null) {
                $this->assertSame($detail, $e->detail);
            }
        }
        $this->assertSame([], $this->registry()->all(), 'nothing is saved when refused');
    }

    public function testCreateDefaultsAndParameters(): void
    {
        $action = $this->registry()->create($this->input(['params' => [
            ['name' => 'user', 'label' => 'To', 'type' => 'user', 'required' => true],
            ['name' => 'why', 'label' => 'Why', 'type' => 'select', 'options' => [['value' => 'a', 'label' => 'A']]],
        ]]));

        $this->assertSame('ok', $action['status']);
        $this->assertSame(10, $action['min_level']);
        $this->assertNull($action['max_records']);
        $this->assertTrue($action['enabled']);
        $this->assertSame(1, $action['position']);
        $this->assertSame(['user', 'why'], array_column($action['params'], 'name'));
        $this->assertTrue($action['params'][0]['required']);
        $this->assertFalse($action['params'][1]['required']);
    }

    public function testOnlyAFunctionWithTheRightSignatureIsRegistered(): void
    {
        $this->assertRefused('function_missing', 'nope', $this->input(['fn' => 'nope']));
        $this->assertRefused('bad_signature', 'revert', $this->input(['fn' => 'revert']));
        $this->assertRefused('invalid_parameters', 'fn', $this->input(['fn' => 'a; DROP TABLE items']));
    }

    public function testRefusedFields(): void
    {
        $this->assertRefused('parameter_missing', 'label', $this->input(['label' => ' ']));
        $this->assertRefused('invalid_parameters', 'scope', $this->input(['scope' => 'table']));
        foreach (['bdus_users', 'tags', 'no_such_table'] as $tb) {
            $this->assertRefused('invalid_parameters', 'tb', $this->input(['tb' => $tb]));
        }
        foreach ([0, 20, 39] as $level) {
            $this->assertRefused('invalid_parameters', 'min_level', $this->input(['min_level' => $level]));
        }
        $this->assertRefused('invalid_parameters', 'max_records', $this->input(['max_records' => 0]));
        $this->assertRefused('invalid_parameters', 'max_records', $this->input(['max_records' => 20001]));
        $this->assertRefused('invalid_parameters', 'timeout_s', $this->input(['timeout_s' => 601]));
    }

    public function testRefusedParameters(): void
    {
        $p = ['name' => 'x', 'label' => 'X', 'type' => 'text'];
        $cases = [
            'params'                  => 'nope',
            'params[0].name'          => [['name' => 'X y'] + $p],
            'params[1].name'          => [$p, $p],
            'params[0].type'          => [['type' => 'sql'] + $p],
            'params[0].options'       => [['type' => 'select', 'options' => []] + $p],
            'params[0].vocabulary'    => [['type' => 'vocabulary', 'vocabulary' => 'nope'] + $p],
        ];
        foreach ($cases as $detail => $params) {
            $this->assertRefused('invalid_parameters', $detail, $this->input(['params' => $params]));
        }
    }

    public function testDuplicateUpdateAndDelete(): void
    {
        $registry = $this->registry();
        $a = $registry->create($this->input());
        $b = $registry->create($this->input(['fn' => 'revert', 'scope' => 'record']));
        $this->assertSame(2, $b['position']);

        try {
            $registry->create($this->input());
            $this->fail('expected db_action_duplicate');
        } catch (ActionError $e) {
            $this->assertSame('db_action_duplicate', $e->errorCode);
        }

        $a2 = $registry->update($a['id'], $this->input(['label' => 'Assign records', 'enabled' => false]));
        $this->assertSame('Assign records', $a2['label']);
        $this->assertFalse($a2['enabled']);
        $this->assertSame($a['position'], $a2['position']);
        $this->assertNull($registry->update(999, $this->input()));

        $this->assertTrue($registry->delete($a['id']));
        $this->assertFalse($registry->delete($a['id']));
        $this->assertCount(1, $registry->all());
    }

    public function testStatusSaysWhatBecameOfTheFunction(): void
    {
        $this->registry()->create($this->input());
        $this->assertSame('function_missing', $this->registry([])->all()[0]['status']);
        $this->assertSame('bad_signature', $this->registry(['assign_to' => 'record'])->all()[0]['status']);
    }

    public function testRegistrationsFollowTheirTable(): void
    {
        $this->registry()->create($this->input());
        ToDB::renameTable(static::$db, 'items', 'things');
        $this->assertSame('things', $this->registry()->all()[0]['tb']);
        ToDB::renameTable(static::$db, 'things', 'items');
        $this->assertSame('items', $this->registry()->all()[0]['tb']);

        \DbAction\Registry::deleteTable(static::$db, 'items');
        $this->assertSame([], $this->registry()->all());
    }

    public function testSqliteHasNoActions(): void
    {
        $call = fn(string $method, array $post = []) =>
            $this->callController($this->makeController(self::CTRL, [], $post), $method);

        $this->assertFalse($call('listRegistrations')['supported']);
        $this->assertSame([], $call('listFunctions')['functions']);
        $this->assertSame('engine_not_supported', $call('createRegistration', $this->input())['code']);
    }

    public function testOnlyTheSuperAdminReachesTheRegistry(): void
    {
        $this->setPrivilege(10);
        foreach (['listRegistrations', 'listFunctions', 'createRegistration', 'updateRegistration', 'deleteRegistration'] as $method) {
            $res = $this->callController($this->makeController(self::CTRL, [], $this->input()), $method);
            $this->assertSame('not_enough_privilege', $res['code'], $method);
        }
    }
}
