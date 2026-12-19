<?php

namespace Tests\Integration;

use Tests\Support\DbActionRunCase;

/** DbAction\Runner on MariaDB. */
class DbActionRunMariadbTest extends DbActionRunCase
{
    protected static function engine(): string
    {
        return 'mysql';
    }

    protected static function functions(): array
    {
        $fn = fn(string $body) => '(p_id bigint, p_params json, p_caller json) returns json modifies sql data begin '
            . $body . " return '{}'; end";

        return [
            'bda_all'     => '(p_ids json, p_params json, p_caller json) returns json modifies sql data begin
                update items set status = json_value(p_params, \'$.value\') where json_contains(p_ids, cast(id as char));
                return json_object(\'message\', \'all\'); end',
            'bda_mark'    => $fn("update items set status = json_value(p_params, '$.value') where id = p_id;
                return json_object('message', concat('marked by ', json_value(p_caller, '$.name')));"),
            'bda_nothing' => $fn(''),
            'bda_retag'   => $fn("update tags set label = 'b' where id_link = p_id;"),
            'bda_remove'  => $fn('delete from items where id = p_id;'),
            'bda_fail'    => $fn("update items set status = 'x' where id = p_id; signal sqlstate '45000' set message_text = 'Not this one';"),
            'bda_slow'    => $fn("update items set status = 'x' where id = p_id; do sleep(3);"),
        ];
    }

    protected function sleepSql(): string
    {
        return 'SELECT SLEEP(1.2)';
    }
}
