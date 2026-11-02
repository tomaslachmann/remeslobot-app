<?php

namespace App\Support\Tenancy\Internal;

use Illuminate\Database\Connection;

/** Společné sestavení explicitních RLS politik. */
final class RowPolicies
{
    public const CURRENT_USER = "nullif(current_setting('app.user_id', true), '')::uuid";

    public const CURRENT_COMPANY = "nullif(current_setting('app.company_id', true), '')::uuid";

    public const IN_ACTION = "current_setting('app.in_action', true)";

    public const USER_ACTION = "current_setting('app.in_action', true) = 'user:' || current_setting('app.user_id', true)";

    /** @param array<'select'|'insert'|'update'|'delete', array{using?: string, check?: string}> $policies */
    public static function enable(Connection $db, string $table, array $policies, string $prefix = 'company'): void
    {
        $quoted = $db->getQueryGrammar()->wrapTable($table);
        $db->statement("alter table {$quoted} enable row level security");
        $db->statement("alter table {$quoted} force row level security");
        foreach ($policies as $command => $policy) {
            $db->statement(sprintf(
                'create policy %s_%s on %s for %s%s%s',
                $prefix, $command, $quoted, $command,
                isset($policy['using']) ? " using ({$policy['using']})" : '',
                isset($policy['check']) ? " with check ({$policy['check']})" : '',
            ));
        }
    }

    public static function requireActionForDelete(Connection $db, string $table): void
    {
        $db->statement(<<<'SQL'
            create or replace function require_action_for_delete() returns trigger language plpgsql as $$
            begin
                if coalesce(current_setting('app.in_action', true), '') = ''
                    or current_setting('app.in_action', true) is distinct from current_setting('app.company_id', true) then
                    raise exception 'Mazat data jde jen přes Actions::run.' using errcode = '42501';
                end if;
                return old;
            end
            $$
            SQL);
        $db->statement(sprintf('create trigger require_action_for_delete before delete on %s for each statement execute function require_action_for_delete()', $db->getQueryGrammar()->wrapTable($table)));
    }

    public static function requireUserActionForDelete(Connection $db, string $table): void
    {
        $db->statement(<<<'SQL'
            create or replace function require_user_action_for_delete() returns trigger language plpgsql as $$
            begin
                if coalesce(current_setting('app.user_id', true), '') = ''
                    or current_setting('app.in_action', true) is distinct from 'user:' || current_setting('app.user_id', true) then
                    raise exception 'Mazat uživatelská data jde jen přes uživatelskou akci.' using errcode = '42501';
                end if;
                return old;
            end
            $$
            SQL);
        $db->statement(sprintf('create trigger require_user_action_for_delete before delete on %s for each statement execute function require_user_action_for_delete()', $db->getQueryGrammar()->wrapTable($table)));
    }
}
