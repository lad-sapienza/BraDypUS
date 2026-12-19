<?php

namespace Tests\Integration;

use Tests\Support\DbActionRunCase;

/** DbAction\Runner on PostgreSQL. */
class DbActionRunPgsqlTest extends DbActionRunCase
{
    protected static function engine(): string
    {
        return 'pgsql';
    }

    protected static function functions(): array
    {
        $fn = fn(string $body) => '(p_id bigint, p_params jsonb, p_caller jsonb) returns jsonb language plpgsql as $$ begin '
            . $body . " return '{}'::jsonb; end \$\$";

        return [
            'bda_all'     => '(p_ids bigint[], p_params jsonb, p_caller jsonb) returns jsonb language plpgsql as $$ begin
                update items set status = p_params->>\'value\' where id = any(p_ids); return \'{"message": "all"}\'::jsonb; end $$',
            'bda_mark'    => $fn("update items set status = p_params->>'value' where id = p_id;
                return jsonb_build_object('message', 'marked by ' || (p_caller->>'name'));"),
            'bda_nothing' => $fn(''),
            'bda_retag'   => $fn("update tags set label = 'b' where id_link = p_id;"),
            'bda_remove'  => $fn('delete from items where id = p_id;'),
            'bda_fail'    => $fn("update items set status = 'x' where id = p_id; raise exception 'Not this one';"),
            'bda_slow'    => $fn("update items set status = 'x' where id = p_id; perform pg_sleep(3);"),
        ];
    }

    protected function sleepSql(): string
    {
        return 'SELECT pg_sleep(1.2)';
    }
}
