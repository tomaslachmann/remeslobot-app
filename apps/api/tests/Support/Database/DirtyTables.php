<?php

namespace Tests\Support\Database;

use Illuminate\Database\Connection;

/**
 * Úklid schématu `public` mezi testy: `truncate … restart identity cascade` jen tabulek, na které
 * test sáhl, místo všech. Před testem je databáze po úklidu předchozího testu většinou čistá
 * a úklid pak nestojí nic; TRUNCATE všech tabulek stál v každém `setUp` desítky milisekund.
 *
 * Zašpiněná tabulka má aspoň jednu stránku (i jen s mrtvými řádky), nebo sekvenci, ze které se
 * od posledního `restart identity` četlo. Čistá tabulka je tak po TRUNCATE prázdná bez stránek
 * a nové řádky leží v pořadí vložení jako dřív; DELETE místo TRUNCATE by po vacuu zaplňoval díry
 * a rozbil testy, které čtou bez `order by` (ověřeno celou sadou 2. 12. 2026).
 */
final class DirtyTables
{
    /** @param  list<string>  $preserved  referenční data, která se nečistí */
    public static function truncate(Connection $owner, array $preserved): void
    {
        $tables = array_values(array_diff(self::dirty($owner), $preserved));

        if ($tables !== []) {
            $owner->statement('truncate table '.implode(', ', array_map(fn (string $t) => '"'.$t.'"', $tables)).' restart identity cascade');
        }
    }

    /** @return list<string> */
    private static function dirty(Connection $owner): array
    {
        return array_column($owner->select(<<<'SQL'
            select c.relname as name
            from pg_class c
            join pg_namespace n on n.oid = c.relnamespace
            where n.nspname = 'public' and c.relkind = 'r' and pg_relation_size(c.oid) > 0
            union
            select t.relname
            from pg_sequences s
            join pg_namespace n on n.nspname = s.schemaname
            join pg_class seq on seq.relname = s.sequencename and seq.relnamespace = n.oid
            join pg_depend d on d.objid = seq.oid and d.classid = 'pg_class'::regclass
                and d.refclassid = 'pg_class'::regclass and d.deptype in ('a', 'i')
            join pg_class t on t.oid = d.refobjid
            where s.schemaname = 'public' and s.last_value is not null
            SQL), 'name');
    }
}
