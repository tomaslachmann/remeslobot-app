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

    /**
     * Sloupce, které role smí měnit sloupcovým právem, abecedně.
     *
     * @return list<string>
     */
    public static function updatableColumns(string $role, string $table): array
    {
        return array_column(DB::connection(Connections::OWNER)->select(<<<'SQL'
            select column_name from information_schema.column_privileges
            where grantee = ? and table_schema = current_schema() and table_name = ? and privilege_type = 'UPDATE'
            order by column_name
            SQL, [$role, $table]), 'column_name');
    }
}
