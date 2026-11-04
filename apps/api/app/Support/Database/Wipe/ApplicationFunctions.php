<?php

namespace App\Support\Database\Wipe;

use Illuminate\Database\PostgresConnection;

/**
 * Funkce a procedury ve schématech aplikace (#377). Laravel při `db:wipe` maže jen tabulky
 * (pohledy a typy na požádání), funkce nechá. Migrace je pak zakládá přes
 * `create or replace function`, které ponechá staré granty a změněný návratový typ odmítne,
 * takže databáze po `migrate:fresh` neodpovídá migracím.
 */
final class ApplicationFunctions
{
    /**
     * Smaže funkce a procedury ze schémat, ve kterých Laravel maže tabulky (`search_path`
     * spojení). Funkce rozšíření (`pg_depend` s `deptype = 'e'`, třeba `btree_gist`) zůstanou,
     * patří rozšíření a zmizí jen s ním; `pg_catalog` a `information_schema` se nikdy nemažou.
     * Volat po smazání tabulek: triggery zmizí s nimi a funkce za nimi už nic nedrží.
     * `cascade` jako u tabulek: smaže i to, co na funkci ještě visí (pohled, kontrola domény).
     */
    public static function drop(PostgresConnection $connection): void
    {
        $schemas = array_values(array_diff(
            $connection->getSchemaBuilder()->getCurrentSchemaListing(),
            ['pg_catalog', 'information_schema'],
        ));
        if ($schemas === []) {
            return;
        }

        $placeholders = implode(', ', array_fill(0, count($schemas), '?'));
        /** @var list<object{routine: string}> $rows */
        $rows = $connection->select(<<<SQL
            select format('%I.%I(%s)', n.nspname, p.proname, pg_get_function_identity_arguments(p.oid)) as routine
            from pg_proc p
            join pg_namespace n on n.oid = p.pronamespace
            where n.nspname in ({$placeholders})
              and p.prokind in ('f', 'p')
              and not exists (
                  select from pg_depend d
                  where d.classid = 'pg_proc'::regclass and d.objid = p.oid and d.deptype = 'e'
              )
            SQL, $schemas);

        if ($rows !== []) {
            $connection->statement('drop routine '.implode(', ', array_column($rows, 'routine')).' cascade');
        }
    }
}
