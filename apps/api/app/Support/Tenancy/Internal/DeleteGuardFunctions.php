<?php

namespace App\Support\Tenancy\Internal;

use Illuminate\Database\Connection;

/** Funkce mazacích triggerů; volají se s právy aktuální databázové role. */
final class DeleteGuardFunctions
{
    public static function install(Connection $db, bool $allowPrivileged): void
    {
        self::installCompany($db, $allowPrivileged);
        self::installUser($db, $allowPrivileged);
    }

    public static function installCompany(Connection $db, bool $allowPrivileged): void
    {
        $bypass = self::bypass($allowPrivileged);
        $db->statement(<<<SQL
            create or replace function require_action_for_delete() returns trigger language plpgsql as \$\$
            begin
                {$bypass}
                if coalesce(current_setting('app.in_action', true), '') = ''
                    or current_setting('app.in_action', true) is distinct from current_setting('app.company_id', true) then
                    raise exception 'Mazat data jde jen přes Actions::run.' using errcode = '42501';
                end if;
                return null;
            end
            \$\$
            SQL);
    }

    public static function installUser(Connection $db, bool $allowPrivileged): void
    {
        $bypass = self::bypass($allowPrivileged);
        $db->statement(<<<SQL
            create or replace function require_user_action_for_delete() returns trigger language plpgsql as \$\$
            begin
                {$bypass}
                if coalesce(current_setting('app.user_id', true), '') = ''
                    or current_setting('app.in_action', true) is distinct from 'user:' || current_setting('app.user_id', true) then
                    raise exception 'Mazat uživatelská data jde jen přes uživatelskou akci.' using errcode = '42501';
                end if;
                return null;
            end
            \$\$
            SQL);
    }

    private static function bypass(bool $allowPrivileged): string
    {
        return $allowPrivileged ? <<<'SQL'
            if exists (select 1 from pg_catalog.pg_roles where rolname = current_user and (rolsuper or rolbypassrls)) then
                return null;
            end if;
            SQL : '';
    }
}
