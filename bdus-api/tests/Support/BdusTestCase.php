<?php

namespace Tests\Support;

use PHPUnit\Framework\TestCase;
use DB\DB;
use Config\Config;
use DB\System\Manage;
use DB\System\Migrations\M011_ConfigToDb;
use Adbar\Dot;
use Monolog\Logger;
use Monolog\Handler\NullHandler;

/**
 * Base class for all BraDypUS tests.
 *
 * Provides:
 *  - $db   : DB instance backed by a fresh in-memory SQLite DB
 *  - $cfg  : Config instance loaded from tests/fixtures/cfg/
 *  - $log  : silent Monolog logger (NullHandler)
 *
 * The in-memory DB is recreated for every test class (setUpBeforeClass),
 * so tests within the same class share state (fast), but classes are isolated.
 *
 * Helper methods:
 *  - makeController(string $class, array $get, array $post): Controller
 *  - callController(Controller $ctrl, string $method): array   (decoded JSON)
 */
abstract class BdusTestCase extends TestCase
{
    protected static DB     $db;
    protected static Config $cfg;
    protected static Logger $log;

    // ── Boot once per test class ──────────────────────────────────────────
    public static function setUpBeforeClass(): void
    {
        // Simulate a logged-in super-admin so \Auth\Authorization::can() passes.
        // privilege = 1 satisfies every privilege level check (all are < N where N >= 2).
        \Auth\CurrentUser::set([
            'id'        => 1,
            'name'      => 'Test Admin',
            'email'     => 'test@example.com',
            'privilege' => 1,
            'app'       => 'test',
        ]);

        // Silent logger
        static::$log = new Logger('test');
        static::$log->pushHandler(new NullHandler());

        // In-memory SQLite DB via custom_connection
        static::$db = new DB('bdus_test', [
            'db_engine' => 'sqlite',
            'db_path'   => ':memory:',
        ]);
        static::$db->setLog(static::$log);

        // Config bootstrap (config.json) comes from the fixture directory.
        $dot = new Dot();
        static::$cfg = new Config(
            $dot,
            __DIR__ . '/../fixtures/cfg/'
        );

        // Point the template Loader at the fixtures directory so controller
        // integration tests can resolve fixture templates without a real project dir.
        \Template\Loader::setProjectsRoot(__DIR__ . '/../fixtures/');

        // Schema + seed data
        static::createSchema();

        // Configuration is database-backed, as in production (#59): the JSON files in
        // tests/fixtures/cfg/ are only the seed imported here (like migration M011 does) and are
        // never written. static::$cfg is rebuilt on top of the freshly filled bdus_cfg_* tables.
        M011_ConfigToDb::run(new Manage(static::$db), __DIR__ . '/../fixtures/');
        \File\ConfigSeed::ensure(static::$db);   // files are a configured table, as in a real app
        static::$cfg = new Config(new Dot(), __DIR__ . '/../fixtures/cfg/', static::$db);

        static::seedData();
    }

    public static function tearDownAfterClass(): void
    {
        \Auth\Authorization::setAccessProvider(null);
    }

    // ── Schema ────────────────────────────────────────────────────────────
    protected static function createSchema(): void
    {
        // Project-level test tables (not system tables)
        static::$db->execInTransaction('
            CREATE TABLE items (
                id          INTEGER PRIMARY KEY AUTOINCREMENT,
                creator     TEXT,
                name        TEXT,
                description TEXT,
                status      TEXT,
                score       TEXT,
                email_addr  TEXT,
                geo_data    TEXT,
                ref_code    TEXT,
                birth_date  TEXT,
                lang_code   TEXT,
                category    TEXT,
                cat_ref     INTEGER
            )
        ');

        static::$db->execInTransaction('
            CREATE TABLE tags (
                id         INTEGER PRIMARY KEY AUTOINCREMENT,
                label      TEXT,
                id_link    INTEGER,
                cat_ref    INTEGER
            )
        ');

        // categories: lookup table referenced via id_from_tb by items.cat_ref
        // and tags.cat_ref. Used by JsonFilterLookupTest.
        static::$db->execInTransaction('
            CREATE TABLE categories (
                id    INTEGER PRIMARY KEY AUTOINCREMENT,
                name  TEXT,
                macro TEXT
            )
        ');

        // reviews: linked to items via an explicit FK column (backlink style, not plugin).
        // Used by JsonFilterBacklinkTest to verify the buildFkSubquery path.
        // id_link is required because the items backlink config
        // ("items:reviews:item_ref") makes Record\Read::getBackLinks query it
        // (PAThs-style via table); it stays NULL in the seed, so backlinks
        // resolve to empty without erroring.
        static::$db->execInTransaction('
            CREATE TABLE reviews (
                id         INTEGER PRIMARY KEY AUTOINCREMENT,
                item_ref   INTEGER,
                reviewer   TEXT,
                content    TEXT,
                rating     INTEGER,
                id_link    INTEGER
            )
        ');

        // All system tables via the canonical schema registry — stays in sync
        // automatically whenever Structure JSON files or available_tables change.
        $manage = new \DB\System\Manage(static::$db);
        foreach ($manage->available_tables as $table) {
            $manage->createTable($table);
        }
    }

    // ── Seed ──────────────────────────────────────────────────────────────
    protected static function seedData(): void
    {
        $items = [
            ['Alpha item',   'First description',  'active'],
            ['Beta item',    'Second description', 'inactive'],
            ['Gamma item',   'Third description',  'active'],
            ['Delta thing',  'Fourth description', 'pending'],
            ['Epsilon thing','Fifth description',  'active'],
        ];
        foreach ($items as $i => [$name, $desc, $status]) {
            static::$db->execInTransaction(
                "INSERT INTO items (creator, name, description, status)
                 VALUES ('admin', '$name', '$desc', '$status')"
            );
        }

        // Lookup values referenced by items.cat_ref / tags.cat_ref (id_from_tb)
        static::$db->execInTransaction(
            "INSERT INTO categories (name, macro)
             VALUES ('Ceramics', 'Artefacts'), ('Metal', 'Artefacts'), ('Charcoal', 'Ecofacts')"
        );

        // Link items to categories:
        // - item 1 (Alpha item) → Ceramics
        // - item 2 (Beta item)  → Metal
        // - items 3-5           no category
        static::$db->execInTransaction(
            "UPDATE items SET cat_ref = 1 WHERE id = 1"
        );
        static::$db->execInTransaction(
            "UPDATE items SET cat_ref = 2 WHERE id = 2"
        );

        // A couple of tags linked to item 1 (plugin-style: id_link);
        // tag-a also references the Ceramics category (lookup inside a plugin)
        static::$db->execInTransaction(
            "INSERT INTO tags (label, id_link, cat_ref)
             VALUES ('tag-a', 1, 1), ('tag-b', 1, NULL)"
        );

        // Reviews: linked via explicit FK (backlink-style).
        // - item 1 (Alpha item)  reviewed by alice (rating 5) and bob (rating 4)
        // - item 2 (Beta item)   reviewed by bob (rating 3)
        // - item 3 (Gamma item)  no reviews
        static::$db->execInTransaction(
            "INSERT INTO reviews (item_ref, reviewer, content, rating)
             VALUES (1, 'alice', 'Excellent', 5),
                    (1, 'bob',   'Very good', 4),
                    (2, 'bob',   'Average',   3)"
        );

        // A file (image) and a document linked to item 1 via bdus_file_links
        static::$db->execInTransaction(
            "INSERT INTO bdus_files (id, uuid, creator, ext, keywords, description, filename)
             VALUES (1, '" . static::fileUuid(1) . "', 'admin', 'jpg', 'photo', 'A photo', 'photo'),
                    (2, '" . static::fileUuid(2) . "', 'admin', 'pdf', 'doc',   'A document', 'document')"
        );
        static::$db->execInTransaction(
            "INSERT INTO bdus_file_links (file_id, table_name, record_id, sort)
             VALUES (1, 'items', 1, 1),
                    (2, 'items', 1, 2)"
        );

        // A manual link between item 1 and item 2 (record↔record, not a file link)
        static::$db->execInTransaction(
            "INSERT INTO bdus_userlinks (tb_one, id_one, tb_two, id_two, sort)
             VALUES ('items', 1, 'items', 2, 1)"
        );

        // An RS entry linking item 1 (first=1) to item 2 (second=2) — integer IDs
        static::$db->execInTransaction(
            "INSERT INTO bdus_rs (tb, first, second, relation) VALUES ('items', 1, 2, 1)"
        );

        // Vocabulary entries for the 'test_cat' set (used by RecordCtrlFieldOptionsTest)
        static::$db->execInTransaction(
            "INSERT INTO bdus_vocabularies (voc, def, sort) VALUES
               ('test_cat', 'Cat-A', 1),
               ('test_cat', 'Cat-B', 2),
               ('test_cat', 'Cat-C', 3),
               ('other_set', 'Other-X', 1)"
        );

        // A couple of log entries
        $now = time();
        static::$db->execInTransaction(
            "INSERT INTO bdus_log (channel, level, message, time)
             VALUES
               ('test', 200, 'Info message',  " . ($now - 3600) . "),
               ('test', 400, 'Error message', " . ($now - 100)  . ")"
        );
    }

    // ── Auth helpers ──────────────────────────────────────────────────────

    /**
     * Change the privilege of the simulated logged-in user for a single assertion,
     * then restore it to the default super-admin value (1).
     *
     * Usage:
     *   $this->setPrivilege(99);   // low-privilege user
     *   // … assertion expecting 'error' …
     *   $this->setPrivilege(1);    // restore super-admin
     */
    protected function setPrivilege(int $privilege): void
    {
        \Auth\CurrentUser::set([
            'id'        => 1,
            'name'      => 'Test Admin',
            'email'     => 'test@example.com',
            'privilege' => $privilege,
            'app'       => 'test',
        ]);
    }

    // ── Import helpers ────────────────────────────────────────────────────

    /**
     * Puts a file where an import of the current user looks, as a preview does.
     *
     * @return string the temp_id
     */
    protected function plantImport(string $content, ?string $tempId = null, string $kind = 'data'): string
    {
        $tempId ??= \Upload\Temp::newId();
        $temp   = \Upload\Temp::forCurrentUser();
        $source = (string) tempnam(sys_get_temp_dir(), 'bdus_test_');
        file_put_contents($source, $content);
        $temp->claim($temp->addChunk(null, 0, $source), $tempId, $kind);
        unlink($source);

        return $tempId;
    }

    // ── Controller helpers ────────────────────────────────────────────────

    /**
     * Instantiate a controller with injected dependencies.
     *
     * @param string $class  FQCN e.g. 'Bdus\Controllers\Record', or legacy short name e.g. 'Bdus\\Controllers\\Record'
     * @param array  $get    Simulated $_GET params (obj/method not needed)
     * @param array  $post   Simulated $_POST params
     */
    /**
     * Deterministic uuid for the test file with integer id $id (so a fixture row and
     * the on-disk name a test expects can be written without a lookup).
     */
    public static function fileUuid(int $id): string
    {
        return sprintf('00000000-0000-4000-8000-%012d', $id);
    }

    /** Inserts a `bdus_files` row with a deterministic uuid and returns that uuid. */
    protected static function insertFile(int $id, string $ext, string $filename = 'f', string $creator = 'test'): string
    {
        $uuid = static::fileUuid($id);
        static::$db->query(
            'INSERT INTO bdus_files (id, uuid, creator, ext, filename) VALUES (?, ?, ?, ?, ?)',
            [$id, $uuid, $creator, $ext, $filename],
            'boolean'
        );
        return $uuid;
    }

    protected function makeController(string $class, array $get = [], array $post = []): \Bdus\Controller
    {
        $ctrl = new $class($get, $post, array_merge($get, $post));
        $ctrl->setDB(static::$db);
        $ctrl->setCfg(static::$cfg);
        $ctrl->setLog(static::$log);

        // Mirror the Dispatcher: group rules and locks of the current principal.
        \Auth\Authorization::setAccessProvider(
            fn() => \Auth\Access::forCurrentUser(static::$db, static::$cfg)
        );
        return $ctrl;
    }

    /**
     * Everything `$emit` writes, including what it flushes out of its buffer (File\Send does,
     * so a plain ob_start()/ob_get_clean() pair would miss it).
     */
    protected function captureOutput(callable $emit): string
    {
        $out = '';
        ob_start(function (string $chunk) use (&$out): string {
            $out .= $chunk;
            return '';
        });
        try {
            $emit();
        } finally {
            ob_end_clean();
        }
        return $out;
    }

    /**
     * Call a public controller method, capture its JSON output, decode and return.
     *
     * @throws \JsonException on invalid JSON
     */
    protected function callController(\Bdus\Controller $ctrl, string $method): array
    {
        ob_start();
        $ctrl->$method();
        $raw = ob_get_clean();
        return json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
    }
}
