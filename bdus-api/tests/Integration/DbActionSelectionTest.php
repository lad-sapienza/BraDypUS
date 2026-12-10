<?php

namespace Tests\Integration;

use DbAction\ActionError;
use DbAction\Selection;
use Tests\Support\BdusTestCase;

/** DbAction\Selection: the records of a group action, from the search the user has open. */
class DbActionSelectionTest extends BdusTestCase
{
    private function resolve(mixed $search, int $max = 100): array
    {
        return (new Selection(static::$db, static::$cfg))->resolve('items', $search, $max);
    }

    public function testTheShapesOfTheRecordList(): void
    {
        $this->assertSame([1, 2, 3, 4, 5], $this->resolve(['search_type' => 'all', 'search' => ''])['ids']);
        $this->assertSame([4, 5], $this->resolve(['search_type' => 'fast', 'search' => 'thing'])['ids']);
        $this->assertSame([1, 3, 5], $this->resolve(['filter' => ['status' => ['_eq' => 'active']]])['ids']);
        $this->assertSame([2], $this->resolve(['search_type' => 'sqlExpert', 'querytext' => "items.status = 'inactive'", 'join' => ''])['ids']);
    }

    public function testOverTheLimitOnlyTheCountIsGiven(): void
    {
        $this->assertSame(['count' => 5, 'ids' => []], $this->resolve(['search_type' => 'all'], 4));
    }

    public function testWhatTheListWouldTakeAsTheWholeTableIsRefused(): void
    {
        $refused = [
            null, [], 'all',
            ['search_type' => 'nonsense'],
            ['search_type' => 'all', 'search' => 'thing'],
            ['search_type' => 'fast', 'search' => '  '],
            ['search_type' => 'sqlExpert', 'querytext' => ''],
            ['filter' => []],
            ['filter' => ['_and' => []]],
            ['filter' => ['no_such_field' => ['_eq' => 1]]],
            ['filter' => ['status' => ['_eq' => 'active']], 'search_type' => 'all'],
            ['q_status' => 'active'],
        ];
        foreach ($refused as $search) {
            try {
                $this->resolve($search);
                $this->fail('accepted: ' . json_encode($search));
            } catch (ActionError $e) {
                $this->assertContains($e->errorCode, ['parameter_missing', 'invalid_parameters']);
            }
        }
    }

    public function testOnlyRowsTheUserMayRead(): void
    {
        \Auth\CurrentUser::set(['id' => 9, 'name' => 'u', 'email' => 'u@example.com', 'privilege' => 39, 'app' => 'test']);
        try {
            $this->assertSame(0, $this->resolve(['search_type' => 'all'])['count']);
        } finally {
            $this->setPrivilege(1);
        }
    }
}
