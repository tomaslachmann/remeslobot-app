<?php

namespace Tests\Support\Database;

use App\Support\Tenancy\Connections;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;

/**
 * Záloha a obnova celé testovací databáze pro test s `CleanDatabase`: obsah všech tabulek se odloží do schématu
 * `test_backup` a {@see self::restore()} ho vrátí místo toho, co v nich mezitím vzniklo. Jako u skutečné obnovy se tak
 * vrátí i `erasure_ledger` a log událostí. Volající schéma nakonec smaže ({@see self::drop()}).
 */
final class DatabaseBackup
{
    private const string SCHEMA = 'test_backup';

    public static function take(): void
    {
        self::drop();
        $owner = self::owner();
        $owner->statement('create schema '.self::SCHEMA);
        foreach (array_keys(self::tables($owner)) as $table) {
            $owner->statement(sprintf('create table %s."%s" as table public."%2$s"', self::SCHEMA, $table));
        }
    }

    public static function restore(): void
    {
        $owner = self::owner();
        $owner->transaction(function () use ($owner): void {
            // Bez triggerů a cizích klíčů, jako `pg_restore --disable-triggers`: na pořadí tabulek nezáleží.
            $owner->statement("set local session_replication_role = 'replica'");
            $tables = self::tables($owner);
            $owner->statement('truncate table '.implode(', ', array_map(fn (string $table) => "public.\"{$table}\"", array_keys($tables))).' cascade');
            foreach ($tables as $table => $columns) {
                $owner->statement(sprintf('insert into public."%s" (%s) overriding system value select %2$s from %s."%1$s"', $table, $columns, self::SCHEMA));
            }
        });
    }

    public static function drop(): void
    {
        self::owner()->statement('drop schema if exists '.self::SCHEMA.' cascade');
    }

    /** @return array<string, string> tabulka => její sloupce bez generovaných, oddělené čárkou */
    private static function tables(Connection $owner): array
    {
        return array_column($owner->select(<<<'SQL'
            select c.table_name, string_agg(quote_ident(c.column_name), ', ' order by c.ordinal_position) as columns
            from information_schema.columns c
            join information_schema.tables t using (table_schema, table_name)
            where c.table_schema = 'public' and t.table_type = 'BASE TABLE' and c.is_generated = 'NEVER'
            group by c.table_name
            SQL), 'columns', 'table_name');
    }

    private static function owner(): Connection
    {
        return DB::connection(Connections::OWNER);
    }
}
