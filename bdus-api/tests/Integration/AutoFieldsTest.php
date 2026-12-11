<?php

declare(strict_types=1);

namespace Tests\Integration;

use Config\AutoFields;
use Record\Save;
use Tests\Support\BdusTestCase;

/**
 * System fields (`auto`): created_at, updated_at, updated_by — written by the server, whatever the
 * client sends — and the user labels the record carries for `creator` / `updated_by`.
 */
class AutoFieldsTest extends BdusTestCase
{
    private const TB = 'items';
    private const COLS = ['created_at' => 'TIMESTAMP', 'updated_at' => 'TIMESTAMP', 'updated_by' => 'INTEGER'];
    private const USER = 77;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        $alter = new \DB\Alter(static::$db);
        foreach (self::COLS as $col => $type) {
            $alter->addFld(self::TB, $col, $type);
            static::$cfg->setFld(self::TB, $col, [
                'name' => $col, 'label' => $col, 'type' => 'text', 'db_type' => $type,
                'readonly' => true, 'auto' => $col,
            ]);
        }
        static::$db->query(
            'INSERT INTO bdus_users (id, name, email, password, privilege) VALUES (?, ?, ?, ?, ?)',
            [self::USER, 'Ada Tester', 'ada@example.test', 'x', 1],
            'boolean'
        );
    }

    public static function tearDownAfterClass(): void
    {
        // Config runs in file mode here: put the fixture files back as they were.
        foreach (array_keys(self::COLS) as $col) {
            static::$cfg->deleteFld(self::TB, $col);
        }
        parent::tearDownAfterClass();
    }

    protected function setUp(): void
    {
        parent::setUp();
        \Auth\CurrentUser::set(['id' => self::USER, 'name' => 'Ada Tester', 'email' => 'ada@example.test', 'privilege' => 1, 'app' => 'test']);
    }

    protected function tearDown(): void
    {
        $this->setPrivilege(1);
        parent::tearDown();
    }

    private function saver(): Save
    {
        return new Save(static::$db, static::$cfg, \Auth\Access::forCurrentUser(static::$db, static::$cfg));
    }

    private function row(int $id): array
    {
        return static::$db->query('SELECT * FROM ' . self::TB . ' WHERE id = ?', [$id], 'read')[0];
    }

    private function create(array $core = []): int
    {
        $res = $this->saver()->save(self::TB, null, array_merge(['name' => 'auto-test-' . uniqid()], $core), []);
        $this->assertSame('success', $res['status'], json_encode($res));
        return (int) $res['id'];
    }

    public function testCreateIsStampedByTheServerWhateverTheClientSends(): void
    {
        $id  = $this->create(['created_at' => '1999-01-01 00:00:00', 'updated_at' => '1999-01-01 00:00:00', 'updated_by' => 999]);
        $row = $this->row($id);

        $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/', (string) $row['created_at']);
        $this->assertStringStartsNotWith('1999', (string) $row['created_at']);
        $this->assertStringStartsNotWith('1999', (string) $row['updated_at']);
        $this->assertSame(self::USER, (int) $row['updated_by']);
    }

    public function testCreateFillsTheFieldsEvenWhenTheRequestOmitsThem(): void
    {
        $row = $this->row($this->create());
        $this->assertNotEmpty($row['created_at']);
        $this->assertNotEmpty($row['updated_at']);
        $this->assertSame(self::USER, (int) $row['updated_by']);
    }

    public function testUpdateStampsUpdatedFieldsAndKeepsCreatedAt(): void
    {
        $id = $this->create();
        static::$db->query(
            'UPDATE ' . self::TB . " SET created_at = '2001-01-01 00:00:00', updated_at = '2001-01-01 00:00:00', updated_by = NULL WHERE id = ?",
            [$id], 'boolean'
        );

        $res = $this->saver()->save(self::TB, $id, ['name' => 'auto-test-2-' . uniqid(), 'created_at' => '1999-09-09 00:00:00', 'updated_at' => '1999-09-09 00:00:00'], []);
        $this->assertSame('success', $res['status'], json_encode($res));

        $row = $this->row($id);
        $this->assertStringStartsWith('auto-test-2-', $row['name']);
        $this->assertSame('2001-01-01 00:00:00', $row['created_at'], 'created_at is written once');
        $this->assertStringStartsNotWith('2001', (string) $row['updated_at']);
        $this->assertStringStartsNotWith('1999', (string) $row['updated_at']);
        $this->assertSame(self::USER, (int) $row['updated_by']);
    }

    public function testASaveThatChangesNothingDoesNotTouchTheUpdateFields(): void
    {
        $id = $this->create();
        static::$db->query(
            'UPDATE ' . self::TB . " SET updated_at = '2001-01-01 00:00:00', updated_by = NULL WHERE id = ?",
            [$id], 'boolean'
        );

        $this->saver()->save(self::TB, $id, ['name' => $this->row($id)['name']], []);

        $row = $this->row($id);
        $this->assertSame('2001-01-01 00:00:00', $row['updated_at']);
        $this->assertNull($row['updated_by']);
    }

    public function testDuplicateWritesFreshSystemFields(): void
    {
        $id = $this->create();
        static::$db->query(
            'UPDATE ' . self::TB . " SET created_at = '2001-01-01 00:00:00', updated_at = '2001-01-01 00:00:00', updated_by = 5 WHERE id = ?",
            [$id], 'boolean'
        );

        $ctrl = $this->makeController('Bdus\\Controllers\\Record', ['tb' => self::TB, 'id' => $id], []);
        $res  = $this->callController($ctrl, 'duplicateRecord');
        $this->assertSame('success', $res['status'], json_encode($res));

        $copy = $this->row((int) $res['id']);
        $this->assertStringStartsNotWith('2001', (string) $copy['created_at']);
        $this->assertStringStartsNotWith('2001', (string) $copy['updated_at']);
        $this->assertSame(self::USER, (int) $copy['updated_by']);
    }

    public function testRecordCarriesTheNameOfTheUser(): void
    {
        $id   = $this->create();
        $read = new \Record\Read($id, null, self::TB, static::$db, static::$cfg);
        $core = $read->getCore();

        $this->assertSame('Ada Tester', $core['updated_by']['val_label'] ?? null);
        $this->assertSame(self::USER, $core['updated_by']['val_user']['id'] ?? null);
        $this->assertSame('ada@example.test', $core['updated_by']['val_user']['email'] ?? null, 'an administrator sees the email');
    }

    public function testListsShowTheNameOfTheUserAndSortOnIt(): void
    {
        $id = $this->create();

        $q = new \SQL\QueryFromRequest(
            static::$db, static::$cfg,
            ['tb' => self::TB, 'type' => 'all', 'fields' => ['id' => 'ID', 'updated_by' => 'Updated by']],
            false, true
        );
        $q->setOrder('updated_by', 'asc');
        $q->setLimit(0, 500);
        $byId = array_column($q->getResults(), null, 'id');

        $this->assertSame('Ada Tester', $byId[$id]['@updated_by'] ?? null);
        $this->assertSame(self::USER, (int) $byId[$id]['updated_by'], 'the stored id is still there');
    }

    public function testValidation(): void
    {
        $cfg = static::$cfg;
        $this->assertNull(AutoFields::validate($cfg, self::TB, ['name' => 'updated_at', 'auto' => 'updated_at', 'db_type' => 'TIMESTAMP']));
        $this->assertNull(AutoFields::validate($cfg, self::TB, ['name' => 'x', 'db_type' => 'TEXT']), 'no auto: nothing to check');
        $this->assertSame('invalid_auto_field', AutoFields::validate($cfg, self::TB, ['name' => 'x', 'auto' => 'nope', 'db_type' => 'TEXT']));
        $this->assertSame('auto_field_db_type', AutoFields::validate($cfg, self::TB, ['name' => 'x', 'auto' => 'updated_by', 'db_type' => 'TEXT']));
        $this->assertSame('auto_field_duplicate', AutoFields::validate($cfg, self::TB, ['name' => 'other_date', 'auto' => 'created_at', 'db_type' => 'TIMESTAMP']));
    }

    // ── Fields of type `user` ─────────────────────────────────────

    /** A configured `user` field on the same table, removed again at the end. */
    private function withUserField(callable $test): void
    {
        (new \DB\Alter(static::$db))->addFld(self::TB, 'reviewer_id', 'INTEGER');
        static::$cfg->setFld(self::TB, 'reviewer_id', [
            'name' => 'reviewer_id', 'label' => 'Reviewer', 'type' => 'user', 'db_type' => 'INTEGER', 'readonly' => true,
        ]);
        try {
            $test();
        } finally {
            static::$cfg->deleteFld(self::TB, 'reviewer_id');
            (new \DB\Alter(static::$db))->dropFld(self::TB, 'reviewer_id');
        }
    }

    private function review(int $id, ?int $user): void
    {
        static::$db->query('UPDATE ' . self::TB . ' SET reviewer_id = ? WHERE id = ?', [$user, $id], 'boolean');
    }

    public function testAUserFieldCarriesTheNameInTheRecordAndInLists(): void
    {
        $this->withUserField(function (): void {
            $id = $this->create();
            $this->review($id, self::USER);

            $core = (new \Record\Read($id, null, self::TB, static::$db, static::$cfg))->getCore();
            $this->assertSame('Ada Tester', $core['reviewer_id']['val_label'] ?? null, 'read-only fields too');

            $q = new \SQL\QueryFromRequest(
                static::$db, static::$cfg,
                ['tb' => self::TB, 'type' => 'all', 'fields' => ['id' => 'ID', 'reviewer_id' => 'Reviewer']],
                false, true
            );
            $q->setLimit(0, 500);
            $byId = array_column($q->getResults(), null, 'id');
            $this->assertSame('Ada Tester', $byId[$id]['@reviewer_id'] ?? null);
            $this->assertSame(self::USER, (int) $byId[$id]['reviewer_id']);
        });
    }

    public function testAUserThatDoesNotExistGetsNoName(): void
    {
        $this->withUserField(function (): void {
            $id = $this->create();
            $this->review($id, 4040);
            $core = (new \Record\Read($id, null, self::TB, static::$db, static::$cfg))->getCore();
            $this->assertEmpty($core['reviewer_id']['val_label'] ?? null);
            $this->assertSame(4040, (int) $core['reviewer_id']['val']);
        });
    }

    public function testExportRowsCarryTheNameNextToTheId(): void
    {
        $this->withUserField(function (): void {
            $ctrl = $this->makeController('Bdus\\Controllers\\Record', [], []);
            $method = new \ReflectionMethod($ctrl, 'withUserNames');
            $rows = iterator_to_array($method->invoke($ctrl, [
                ['id' => 1, 'reviewer_id' => self::USER, 'name' => 'a'],
                ['id' => 2, 'reviewer_id' => null, 'name' => 'b'],
            ], ['reviewer_id']));

            $this->assertSame(['id', 'reviewer_id', 'reviewer_id (name)', 'name'], array_keys($rows[0]));
            $this->assertSame('Ada Tester', $rows[0]['reviewer_id (name)']);
            $this->assertNull($rows[1]['reviewer_id (name)']);
        });
    }
}
