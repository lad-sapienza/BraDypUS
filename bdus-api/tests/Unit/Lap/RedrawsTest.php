<?php

namespace Tests\Unit\Lap;

use Lap\Redraws;
use PHPUnit\Framework\TestCase;

/** Which drawing is current when a piece was drawn again. */
class RedrawsTest extends TestCase
{
    private static function d(string $uid, string $id): array
    {
        return ['uid' => $uid, 'lap_id' => $id];
    }

    public function testTheLaterCreationSupersedesTheEarlier(): void
    {
        $map = Redraws::resolve([self::d('2026-01-01T10:00:00', 'A1'), self::d('2026-05-01T10:00:00', 'A1')]);

        $this->assertSame(['2026-01-01T10:00:00' => '2026-05-01T10:00:00'], $map);
    }

    public function testDifferentIdsAreDifferentDrawings(): void
    {
        $this->assertSame([], Redraws::resolve([self::d('2026-01-01T10:00:00', 'A1-D1'), self::d('2026-05-01T10:00:00', 'A1-D2')]));
    }

    public function testThreeVersionsAllPointAtTheLatest(): void
    {
        $map = Redraws::resolve([
            self::d('2026-02-01T10:00:00', 'A1'), self::d('2026-03-01T10:00:00', 'A1'), self::d('2026-01-01T10:00:00', 'A1'),
        ]);

        $this->assertSame(['2026-02-01T10:00:00' => '2026-03-01T10:00:00', '2026-01-01T10:00:00' => '2026-03-01T10:00:00'], $map);
    }

    public function testTheIdIsTrimmedButOtherwiseComparedAsItIs(): void
    {
        $this->assertCount(1, Redraws::resolve([self::d('2026-01-01T10:00:00', ' A1 '), self::d('2026-05-01T10:00:00', 'A1')]));
        $this->assertSame([], Redraws::resolve([self::d('2026-01-01T10:00:00', 'a1'), self::d('2026-05-01T10:00:00', 'A1')]));
        $this->assertSame([], Redraws::resolve([self::d('2026-01-01T10:00:00', 'A-1'), self::d('2026-05-01T10:00:00', 'A1')]));
    }

    public function testNoIdOrNoDateIsLeftAlone(): void
    {
        $this->assertSame([], Redraws::resolve([self::d('2026-01-01T10:00:00', ''), self::d('2026-05-01T10:00:00', '')]));
        $hash = str_repeat('a', 64);
        $this->assertSame([], Redraws::resolve([self::d($hash, 'A1'), self::d('2026-05-01T10:00:00', 'A1')]));
    }

    public function testTheResultDoesNotDependOnTheOrder(): void
    {
        $items = [
            self::d('2026-01-01T10:00:00', 'A1'), self::d('2026-02-01T10:00:00', 'A1'), self::d('2026-03-01T10:00:00', 'A1'),
            self::d('2026-02-01T11:00:00', 'B'), self::d('2026-02-01T12:00:00', 'B'), self::d('2026-01-05T10:00:00', 'C'),
        ];
        $sorted = static function (array $map): array {
            ksort($map);
            return $map;
        };
        $expected = $sorted(Redraws::resolve($items));
        $this->assertCount(3, $expected);

        mt_srand(7);
        for ($i = 0; $i < 20; $i++) {
            shuffle($items);
            $this->assertSame($expected, $sorted(Redraws::resolve($items)));
        }
    }

    public function testCorrectingAnIdBringsTheDrawingBack(): void
    {
        $before = Redraws::resolve([self::d('2026-01-01T10:00:00', 'A1'), self::d('2026-05-01T10:00:00', 'A1')]);
        $after  = Redraws::resolve([self::d('2026-01-01T10:00:00', 'A1-D2'), self::d('2026-05-01T10:00:00', 'A1')]);

        $this->assertNotSame([], $before);
        $this->assertSame([], $after);
    }

    public function testIsDate(): void
    {
        $this->assertTrue(Redraws::isDate('2026-05-01T10:00:00.123'));
        $this->assertTrue(Redraws::isDate('2026-05-01 10:00'));
        $this->assertFalse(Redraws::isDate(str_repeat('a', 64)));
        $this->assertFalse(Redraws::isDate(''));
    }
}
