<?php

namespace Tests\Support;

use App\Support\Tenancy\Roles;
use Illuminate\Support\Facades\DB;

/** Všechny politiky a práva uživatelských tabulek: permissive politika navíc by obešla RLS. */
final class UserPolicyAssertions
{
    public static function check(object $table): void
    {
        expect($table->zapnuta)->toBeTrue("{$table->tabulka}: RLS vypnutá")
            ->and($table->vynucena)->toBeTrue("{$table->tabulka}: RLS není vynucená")
            ->and($table->user_delete_guard)->toBeTrue("{$table->tabulka}: chybí trigger");
        $name = $table->tabulka;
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
        expect(array_keys($byName))->toBe($names, "{$name}: nečekané politiky");
        $column = $name === 'users' ? 'id' : 'user_id';
        $owner = "({$column} = (NULLIF(current_setting('app.user_id'::text, true), ''::text))::uuid)";
        $action = "(current_setting('app.in_action'::text, true) = ('user:'::text || current_setting('app.user_id'::text, true)))";
        $write = "({$owner} AND {$action})";
        foreach ($byName as $policy) {
            expect($policy->roles)->toBe('{public}');
        }
        expect($byName['user_select']->qual)->toBe($owner)
            ->and($byName['user_delete']->qual)->toBe($write)
            ->and($byName['user_insert']->with_check)->toBe($write)
            ->and($byName['user_update']->qual)->toBe($owner)
            ->and($byName['user_update']->with_check)->toBe($write);
        if ($name === 'users') {
            expect($byName['user_company_select']->qual)->toContain('EXISTS', 'm.user_id = users.id', 'm.company_id =', 'app.company_id', "'active'");
            foreach (['id', 'name'] as $column) {
                expect(DB::scalar('select has_column_privilege(?, ?, ?, ?)', [Roles::APP, 'users', $column, 'SELECT']))->toBeTrue();
            }
            foreach (['created_at', 'updated_at'] as $column) {
                expect(DB::scalar('select has_column_privilege(?, ?, ?, ?)', [Roles::APP, 'users', $column, 'SELECT']))->toBeFalse();
            }
            expect(DB::scalar('select has_table_privilege(?, ?, ?)', [Roles::APP, 'users', 'DELETE']))->toBeFalse();
        }
        if ($name === 'user_identities') {
            foreach (['INSERT', 'UPDATE', 'DELETE'] as $privilege) {
                expect(DB::scalar('select has_table_privilege(?, ?, ?)', [Roles::APP, $name, $privilege]))->toBeFalse();
            }
        }
    }
}
