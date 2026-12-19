<?php

namespace Tests\Unit;

use DB\MysqlDump;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class MysqlDumpDefinerTest extends TestCase
{
    public static function lines(): array
    {
        return [
            'function' => [
                "CREATE DEFINER=`root`@`localhost` FUNCTION `f`(a int) RETURNS int(11)\n",
                "CREATE FUNCTION `f`(a int) RETURNS int(11)\n",
            ],
            'trigger' => [
                "/*!50003 CREATE*/ /*!50017 DEFINER=`bdus`@`%`*/ /*!50003 trigger t before insert on x for each row\n",
                "/*!50003 CREATE*/ /*!50003 trigger t before insert on x for each row\n",
            ],
            'view' => [
                "/*!50013 DEFINER=`a``b`@`%` SQL SECURITY DEFINER */\n",
                "/*!50013 SQL SECURITY DEFINER */\n",
            ],
            'row of data' => [
                "(1,'DEFINER=`root`@`localhost`'),\n",
                "(1,'DEFINER=`root`@`localhost`'),\n",
            ],
            'insert' => [
                "INSERT INTO `t` VALUES ('CREATE DEFINER=`r`@`h`');\n",
                "INSERT INTO `t` VALUES ('CREATE DEFINER=`r`@`h`');\n",
            ],
        ];
    }

    #[DataProvider('lines')]
    public function test_definer_is_removed_from_definitions_only(string $line, string $expected): void
    {
        $this->assertSame($expected, MysqlDump::withoutDefiner($line));
    }
}
