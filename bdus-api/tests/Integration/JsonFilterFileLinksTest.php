<?php

namespace Tests\Integration;

use SQL\Filter\FilterException;
use SQL\Filter\JsonFilter;
use Tests\Support\BdusTestCase;

/**
 * The virtual `links` field of the files table (#91): orphans and "linked to table X".
 *
 * File links live in bdus_file_links (N-N, with table_name), so the filter compiles to
 * EXISTS / NOT EXISTS. These tests run the filter against the real tables, on every engine
 * the suite runs on, so a guard that is removed makes them fail.
 *
 * Files: 8101 → items + tags (two links), 8102 → items only, 8103 → no link (orphan),
 *        8104 → tags only.
 */
class JsonFilterFileLinksTest extends BdusTestCase
{
    private JsonFilter $f;

    protected function setUp(): void
    {
        $this->f = new JsonFilter(static::$cfg, 'bdus_files', static::$db->getEngine());

        static::$db->exec('DELETE FROM bdus_file_links WHERE file_id BETWEEN 8101 AND 8104');
        static::$db->exec('DELETE FROM bdus_files WHERE id BETWEEN 8101 AND 8104');
        foreach ([8101, 8102, 8103, 8104] as $id) {
            static::insertFile($id, 'png', "f{$id}");
        }
        $links = [[8101, 'items'], [8101, 'tags'], [8102, 'items'], [8104, 'tags']];
        foreach ($links as $i => [$file, $tb]) {
            static::$db->query(
                'INSERT INTO bdus_file_links (file_id, table_name, record_id, sort) VALUES (?, ?, ?, ?)',
                [$file, $tb, 1, $i + 1],
                'boolean'
            );
        }
    }

    protected function tearDown(): void
    {
        static::$db->exec('DELETE FROM bdus_file_links WHERE file_id BETWEEN 8101 AND 8104');
        static::$db->exec('DELETE FROM bdus_files WHERE id BETWEEN 8101 AND 8104');
    }

    /** @return int[] ids of the test files the filter matches */
    private function ids(array $filter): array
    {
        [$where, $vals] = $this->f->toSql($filter);
        $rows = static::$db->query(
            "SELECT id FROM bdus_files WHERE id BETWEEN 8101 AND 8104 AND {$where} ORDER BY id",
            $vals
        ) ?: [];
        return array_map('intval', array_column($rows, 'id'));
    }

    public function testEmptyLinksAreTheOrphans(): void
    {
        $this->assertSame([8103], $this->ids(['links' => ['_empty' => true]]));
    }

    public function testNonEmptyLinksAreTheLinkedFilesOnceEach(): void
    {
        // 8101 has two links and must still be one row
        $this->assertSame([8101, 8102, 8104], $this->ids(['links' => ['_nempty' => true]]));
    }

    public function testFalseReversesTheEmptyOperators(): void
    {
        $this->assertSame([8101, 8102, 8104], $this->ids(['links' => ['_empty' => false]]));
        $this->assertSame([8103], $this->ids(['links' => ['_nempty' => false]]));
    }

    public function testLinkedToATable(): void
    {
        $this->assertSame([8101, 8102], $this->ids(['links' => ['_eq' => 'items']]));
        $this->assertSame([8101, 8102, 8104], $this->ids(['links' => ['_in' => ['items', 'tags']]]));
    }

    public function testNotLinkedToATableIncludesTheOrphans(): void
    {
        $this->assertSame([8103, 8104], $this->ids(['links' => ['_neq' => 'items']]));
        $this->assertSame([8103], $this->ids(['links' => ['_nin' => ['items', 'tags']]]));
    }

    public function testCombinesWithOtherConditionsInAGroup(): void
    {
        $this->assertSame([8103], $this->ids(['_and' => [
            ['links' => ['_empty' => true]],
            ['filename' => ['_eq' => 'f8103']],
        ]]));
        $this->assertSame([8102, 8103], $this->ids(['_or' => [
            ['links' => ['_empty' => true]],
            ['filename' => ['_eq' => 'f8102']],
        ]]));
    }

    public function testTableNameIsBoundNeverInlined(): void
    {
        [$sql, $vals] = $this->f->toSql(['links' => ['_eq' => "items' OR '1'='1"]]);
        $this->assertStringNotContainsString("OR '1'='1", $sql);
        $this->assertSame(["items' OR '1'='1"], $vals);
        $this->assertSame([], $this->ids(['links' => ['_eq' => "items' OR '1'='1"]]));
    }

    public function testOtherOperatorsAreRefused(): void
    {
        $this->expectException(FilterException::class);
        $this->f->toSql(['links' => ['_contains' => 'items']]);
    }

    public function testTableOperatorNeedsATableName(): void
    {
        $this->expectException(FilterException::class);
        $this->f->toSql(['links' => ['_in' => []]]);
    }

    public function testLinksIsNotAFieldOfOtherTables(): void
    {
        $this->expectException(FilterException::class);
        (new JsonFilter(static::$cfg, 'items', static::$db->getEngine()))
            ->toSql(['links' => ['_empty' => true]]);
    }
}
