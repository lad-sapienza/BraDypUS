<?php

declare(strict_types=1);

namespace Tests\Integration;

use Record\Validator;
use Tests\Support\BdusTestCase;

/**
 * Fields of type `user`: the menu (id and name only, by name, dormant users included, optional
 * group), and the checks on save.
 */
class UserFieldOptionsTest extends BdusTestCase
{
    private const TB    = 'items';
    private const FLD   = 'person_id';
    private const GROUP = 9101;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        (new \DB\Alter(static::$db))->addFld(self::TB, self::FLD, 'INTEGER');
        static::$cfg->setFld(self::TB, self::FLD, [
            'name' => self::FLD, 'label' => 'Person', 'type' => 'user', 'db_type' => 'INTEGER',
        ]);
        foreach ([[801, 'Zoe Twin', 39], [802, 'Zoe Twin', 39], [803, 'Dormant Dan', 40], [804, 'Ada Member', 39]] as [$id, $name, $priv]) {
            static::$db->query(
                'INSERT INTO bdus_users (id, name, email, password, privilege) VALUES (?, ?, ?, ?, ?)',
                [$id, $name, "u{$id}@example.test", 'x', $priv],
                'boolean'
            );
        }
        static::$db->query('INSERT INTO bdus_groups (id, name) VALUES (?, ?)', [self::GROUP, 'user-field-test'], 'boolean');
        static::$db->query('INSERT INTO bdus_user_groups (user_id, group_id) VALUES (?, ?)', [804, self::GROUP], 'boolean');
    }

    public static function tearDownAfterClass(): void
    {
        static::$db->query('DELETE FROM bdus_user_groups WHERE group_id = ?', [self::GROUP], 'boolean');
        static::$db->query('DELETE FROM bdus_groups WHERE id = ?', [self::GROUP], 'boolean');
        static::$db->query('DELETE FROM bdus_users WHERE id IN (801, 802, 803, 804)', [], 'boolean');
        static::$cfg->deleteFld(self::TB, self::FLD);
        (new \DB\Alter(static::$db))->dropFld(self::TB, self::FLD);
        parent::tearDownAfterClass();
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->setPrivilege(1);
        $this->setGroup(null);
    }

    private function setGroup(?int $group): void
    {
        $cfg = ['name' => self::FLD, 'label' => 'Person', 'type' => 'user', 'db_type' => 'INTEGER'];
        if ($group !== null) {
            $cfg['user_group'] = (string) $group;
        }
        static::$cfg->setFld(self::TB, self::FLD, $cfg);
    }

    private function options(array $get = []): array
    {
        $ctrl = $this->makeController('Bdus\\Controllers\\Record', ['tb' => self::TB, 'fld' => self::FLD] + $get);
        return $this->callController($ctrl, 'getFieldOptions');
    }

    private function labels(array $res): array
    {
        return array_column($res['options'], 'label', 'value');
    }

    public function testMenuListsUsersByNameWithDormantOnes(): void
    {
        $res = $this->options(['q' => 'D']);
        $this->assertSame('success', $res['status']);
        $labels = $this->labels($res);
        $this->assertContains('Dormant Dan', $labels, 'a dormant user is selectable');
        foreach ($res['options'] as $o) {
            $this->assertSame(['value', 'label'], array_keys($o), 'only id and name leave');
        }
    }

    public function testSearchRunsOnTheServer(): void
    {
        $labels = $this->labels($this->options(['q' => 'dormant']));
        $this->assertSame(['Dormant Dan'], array_values($labels));
    }

    public function testHomonymsAreToldApartById(): void
    {
        $labels = $this->labels($this->options(['q' => 'Zoe']));
        $this->assertContains('Zoe Twin (#801)', $labels);
        $this->assertContains('Zoe Twin (#802)', $labels);
    }

    public function testGroupLimitsTheMenuButKeepsTheChosenUser(): void
    {
        $this->setGroup(self::GROUP);
        $this->assertSame(['Ada Member'], array_values($this->labels($this->options())));

        $labels = $this->labels($this->options(['include' => '803']));
        $this->assertContains('Dormant Dan', $labels, 'the stored value stays visible');
    }

    public function testNobodyWithoutWriteAccessGetsTheList(): void
    {
        $this->setPrivilege(30);
        $res = $this->options();
        $this->assertSame([], $res['options']);
    }

    public function testSaveChecksTheUser(): void
    {
        $v   = new Validator(static::$db, static::$cfg);
        $cfg = ['name' => self::FLD, 'label' => 'Person', 'type' => 'user'];
        $rules = fn(mixed $value, array $c = null) => array_column(
            $v->validateFieldValue(self::FLD, $value, $c ?? $cfg, self::TB, null), 'rule'
        );

        $this->assertSame([], $rules(803), 'dormant users are fine');
        $this->assertSame([], $rules(''), 'empty is fine');
        $this->assertSame(['user_not_found'], $rules(99999));
        $this->assertSame(['user_not_found'], $rules('abc'));

        $grouped = $cfg + ['user_group' => (string) self::GROUP];
        $this->assertSame([], $rules(804, $grouped));
        $this->assertSame(['user_not_in_group'], $rules(803, $grouped));
    }

    public function testAnUnchangedValueIsNotReproved(): void
    {
        $res = (new \Record\Save(static::$db, static::$cfg, \Auth\Access::forCurrentUser(static::$db, static::$cfg)))
            ->save(self::TB, null, ['name' => 'user-field-' . uniqid(), self::FLD => 803], []);
        $this->assertSame('success', $res['status'], json_encode($res));
        $id = (int) $res['id'];

        $this->setGroup(self::GROUP);   // 803 is not in the group any more
        $v = new Validator(static::$db, static::$cfg);
        $cfg = static::$cfg->get('tables.' . self::TB . '.fields.' . self::FLD);
        $this->assertSame([], $v->validateFieldValue(self::FLD, 803, $cfg, self::TB, $id));
        $this->assertNotSame([], $v->validateFieldValue(self::FLD, 803, $cfg, self::TB, null));
    }

    // ── Filters and versions ──────────────────────────────────────

    private function saveRecord(?int $id, array $core): int
    {
        $res = (new \Record\Save(static::$db, static::$cfg, \Auth\Access::forCurrentUser(static::$db, static::$cfg)))
            ->save(self::TB, $id, $core, []);
        $this->assertSame('success', $res['status'], json_encode($res));
        return (int) $res['id'];
    }

    public function testSearchConfigOffersUserOperatorsOnly(): void
    {
        $ctrl = $this->makeController('Bdus\\Controllers\\Search', ['tb' => self::TB]);
        $res  = $this->callController($ctrl, 'getAdvancedConfig');
        $entry = null;
        foreach ($res['fields'] as $f) {
            if ($f['value'] === self::TB . ':' . self::FLD) {
                $entry = $f;
            }
        }
        $this->assertNotNull($entry);
        $this->assertTrue($entry['user']);
        $this->assertSame(['_eq', '_neq', '_empty', '_nempty'], array_column($entry['operators'], 'value'));
        $this->assertArrayNotHasKey('ref_tb', $entry, 'compared by id: no traversal into the users table');
    }

    public function testFilterMenuHoldsOnlyTheUsersOfTheColumn(): void
    {
        $this->saveRecord(null, ['name' => 'uf-' . uniqid(), self::FLD => 804]);
        $ctrl = $this->makeController('Bdus\\Controllers\\Search', ['tb' => self::TB, 'fld' => self::FLD]);
        $res  = $this->callController($ctrl, 'getUsedValues');

        $this->assertSame('success', $res['status']);
        $labels = array_column($res['options'], 'label', 'value');
        $this->assertSame('Ada Member', $labels['804'] ?? null);
        $this->assertArrayNotHasKey('801', $labels, 'users nobody was assigned to are not offered');
        foreach ($res['options'] as $o) {
            $this->assertSame(['value', 'label'], array_keys($o));
        }
    }

    public function testFilteringByUserId(): void
    {
        $id = $this->saveRecord(null, ['name' => 'uf-' . uniqid(), self::FLD => 803]);
        $q  = new \SQL\QueryFromRequest(static::$db, static::$cfg, [
            'tb' => self::TB, 'type' => 'filter', 'filter' => [self::FLD => ['_eq' => '803']],
        ]);
        $ids = array_column($q->getResults(), 'id');
        $this->assertContains($id, array_map('intval', $ids));
    }

    public function testVersionDiffNamesTheUsers(): void
    {
        $id = $this->saveRecord(null, ['name' => 'uf-' . uniqid(), self::FLD => 803]);
        $this->saveRecord($id, ['name' => 'uf2-' . uniqid(), self::FLD => 804]);
        $rows = static::$db->query('SELECT id FROM bdus_versions WHERE tb = ? AND rowid = ? ORDER BY id DESC', [self::TB, $id], 'read');
        $this->assertNotEmpty($rows, 'a save of a changed record leaves a version');

        $ctrl = $this->makeController('Bdus\\Controllers\\Record', ['id' => $rows[0]['id']]);
        $res  = $this->callController($ctrl, 'getVersionDiff');
        $this->assertContains(self::FLD, $res['user_fields']);
        $this->assertSame('Dormant Dan', $res['user_names'][803] ?? null);
        $this->assertSame('Ada Member', $res['user_names'][804] ?? null);
    }
}
