<?php

namespace Tests\Support;

use App\Support\Tenancy\Roles;
use Illuminate\Support\Facades\DB;

/** Všechny politiky a práva uživatelských tabulek: permissive politika navíc by obešla RLS. */
final class UserPolicyAssertions
{
    public static function check(object $table): void
    {
        expect($table->rls_enabled)->toBeTrue("{$table->table_name}: RLS vypnutá")
            ->and($table->rls_forced)->toBeTrue("{$table->table_name}: RLS není vynucená")
            ->and($table->user_delete_guard)->toBeTrue("{$table->table_name}: chybí trigger");
        $name = $table->table_name;
        $policies = DB::select(<<<'SQL'
            select policyname, roles::text as roles, cmd, qual, with_check
            from pg_policies where schemaname = 'public' and tablename = ? order by policyname
            SQL, [$name]);
        $byName = [];
        foreach ($policies as $policy) {
            $byName[$policy->policyname] = $policy;
        }
        $names = ['user_delete', 'user_insert', 'user_select', 'user_update'];
        if ($name === 'users') {
            array_unshift($names, 'user_company_select');
        }
        if ($name === 'user_identities') {
            $names[] = 'user_identity_verified';
            sort($names);
        }
        expect(array_keys($byName))->toBe($names, "{$name}: nečekané politiky");
        $column = $name === 'users' ? 'id' : 'user_id';
        $owner = "({$column} = (NULLIF(current_setting('app.user_id'::text, true), ''::text))::uuid)";
        $action = "(current_setting('app.in_action'::text, true) = ('user:'::text || current_setting('app.user_id'::text, true)))";
        $write = "({$owner} AND {$action})";
        foreach ($byName as $policy) {
            expect($policy->roles)->toBe('{public}');
        }
        if ($name === 'user_identities') {
            // Restriktivní: vložit jde jen identitu ověřenou v téže transakci (#13).
            $verified = DB::selectOne("select permissive, cmd, with_check from pg_policies where tablename = 'user_identities' and policyname = 'user_identity_verified'");
            expect((array) $verified)->toBe([
                'permissive' => 'RESTRICTIVE', 'cmd' => 'INSERT',
                'with_check' => "((((kind)::text || ':'::text) || (identifier)::text) = current_setting('app.verified_identity'::text, true))",
            ]);
            unset($byName['user_identity_verified']);
        }
        expect($byName['user_select']->qual)->toBe($owner)
            ->and($byName['user_delete']->qual)->toBe($write)
            ->and($byName['user_insert']->with_check)->toBe($write)
            ->and($byName['user_update']->qual)->toBe($owner)
            ->and($byName['user_update']->with_check)->toBe($write);
        if ($name === 'users') {
            $companyRead = <<<'SQL'
                (EXISTS ( SELECT 1
                   FROM memberships m
                  WHERE ((m.user_id = users.id) AND (m.company_id = (NULLIF(current_setting('app.company_id'::text, true), ''::text))::uuid) AND ((m.state)::text = 'active'::text))))
                SQL;
            expect($byName['user_company_select']->qual)->toBe($companyRead);
            foreach (['id', 'name', 'created_at', 'updated_at'] as $column) {
                expect(DB::scalar('select has_column_privilege(?, ?, ?, ?)', [Roles::APP, 'users', $column, 'SELECT']))->toBeTrue();
            }
            expect(DB::scalar('select has_table_privilege(?, ?, ?)', [Roles::APP, 'users', 'DELETE']))->toBeFalse();
        }
        if ($name === 'user_identities') {
            // Ověřenou identitu zapisuje jen registrace a doplnění telefonu (#13); měnit ani mazat ji aplikace nesmí.
            expect(DB::scalar('select has_table_privilege(?, ?, ?)', [Roles::APP, $name, 'INSERT']))->toBeTrue();
            foreach (['UPDATE', 'DELETE'] as $privilege) {
                expect(DB::scalar('select has_table_privilege(?, ?, ?)', [Roles::APP, $name, $privilege]))->toBeFalse();
            }
        }
    }
}
