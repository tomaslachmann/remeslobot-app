<?php

namespace Tests\Support;

use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;

final class TablePrivileges
{
    /** @return list<string> */
    public static function for(string $role, string $table): array
    {
        return array_keys(array_filter((array) DB::connection(Connections::OWNER)->selectOne(<<<'SQL'
            with r(role, table_name) as (select ?::text, ?::text)
            select has_table_privilege(r.role, r.table_name, 'SELECT') as "select",
                   has_table_privilege(r.role, r.table_name, 'INSERT') as "insert",
                   has_table_privilege(r.role, r.table_name, 'UPDATE') as "update",
                   has_table_privilege(r.role, r.table_name, 'DELETE') as "delete",
                   has_table_privilege(r.role, r.table_name, 'TRUNCATE') as "truncate",
                   has_table_privilege(r.role, r.table_name, 'REFERENCES') as "references",
                   has_table_privilege(r.role, r.table_name, 'TRIGGER') as "trigger"
            from r
            SQL, [$role, $table])));
    }
}
