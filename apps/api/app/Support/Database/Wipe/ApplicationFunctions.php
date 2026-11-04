<?php

namespace App\Support\Database\Wipe;

use Illuminate\Database\PostgresConnection;

/**
 * Funkce a další rutiny ve schématech aplikace (#377). Laravel při `db:wipe` maže jen tabulky
 * (pohledy a typy na požádání), funkce nechá. Migrace je pak zakládá přes
 * `create or replace function`, které ponechá staré granty a změněný návratový typ odmítne,
 * takže databáze po `migrate:fresh` neodpovídá migracím.
 */
final class ApplicationFunctions
{
    /**
     * Smaže všechny rutiny (funkce, procedury, agregace i okenní funkce: `drop routine` umí
     * všechny druhy z `pg_proc`) ze schémat, ve kterých Laravel maže tabulky (`search_path`
     * spojení). Funkce rozšíření (`pg_depend` s `deptype = 'e'`, třeba `btree_gist`) zůstanou,
     * patří rozšíření a zmizí jen s ním; `pg_catalog` a `information_schema` se nikdy nemažou.
     * Volat po smazání tabulek: triggery zmizí s nimi a za funkcemi aplikace už nic nevisí.
     * Rutiny, které se volají navzájem, maže jeden příkaz, takže si nepřekáží. `restrict`,
     * ne `cascade` jako u tabulek: co mimo rozsah wipe visí na funkci aplikace (pohled nebo RLS
     * politika v jiném schématu, event trigger), to wipe nesmaže potichu, ale spadne s chybou
     * PostgreSQL, která ten objekt jmenuje.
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
        $rows = $connection->selectFromWriteConnection(<<<SQL
            select format('%I.%I(%s)', n.nspname, p.proname, pg_get_function_identity_arguments(p.oid)) as routine
            from pg_proc p
            join pg_namespace n on n.oid = p.pronamespace
            where n.nspname in ({$placeholders})
              and not exists (
                  select from pg_depend d
                  where d.classid = 'pg_proc'::regclass and d.objid = p.oid and d.deptype = 'e'
              )
            SQL, $schemas);

        if ($rows !== []) {
            $connection->statement('drop routine '.implode(', ', array_column($rows, 'routine')).' restrict');
        }
    }
}
