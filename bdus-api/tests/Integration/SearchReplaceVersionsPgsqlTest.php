<?php

namespace Tests\Integration;

class SearchReplaceVersionsPgsqlTest extends SearchReplaceVersionsTest
{
    protected static function engine(): string
    {
        return 'pgsql';
    }
}
