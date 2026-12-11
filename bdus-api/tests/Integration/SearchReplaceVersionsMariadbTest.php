<?php

namespace Tests\Integration;

class SearchReplaceVersionsMariadbTest extends SearchReplaceVersionsTest
{
    protected static function engine(): string
    {
        return 'mysql';
    }
}
