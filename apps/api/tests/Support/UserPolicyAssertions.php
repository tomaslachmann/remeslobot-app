<?php

namespace Tests\Support;

use App\Support\Tenancy\Roles;
use Illuminate\Support\Facades\DB;

/** Přesný tvar uživatelských politik; další permissive politika by obešla izolaci. */
final class UserPolicyAssertions
{
    public static function check(string $table): void
    {
        $policies = DB::select(<<<'SQL'
            select policyname, roles::text as roles, cmd, qual, with_check
            from pg_policies where schemaname = 'public' and tablename = ? order by policyname
            SQL, [$table]);
        $byName = [];
        foreach ($policies as $policy) {
            $byName[$policy->policyname] = $policy;
        }
        $names = ['user_delete', 'user_insert', 'user_select', 'user_update'];
        if ($table === 'users') {
            $names[] = 'users_identity_lookup';
        }
        expect(array_keys($byName))->toBe($names, "{$table}: nečekané politiky");
        $column = $table === 'users' ? 'id' : 'user_id';
        $owner = "({$column} = (NULLIF(current_setting('app.user_id'::text, true), ''::text))::uuid)";
        $action = "((COALESCE(current_setting('app.in_action'::text, true), ''::text) <> ''::text) AND (current_setting('app.in_action'::text, true) = current_setting('app.company_id'::text, true)))";
        $write = "({$owner} AND {$action})";
        foreach (['user_delete', 'user_insert', 'user_select', 'user_update'] as $name) {
            expect($byName[$name]->roles)->toBe('{public}');
        }
        expect($byName['user_delete']->qual)->toBe($write)
            ->and($byName['user_insert']->with_check)->toBe($write)
            ->and($byName['user_update']->qual)->toBe($owner)
            ->and($byName['user_update']->with_check)->toBe($write);
        if ($table === 'users') {
            $ownerName = DB::scalar("select pg_get_userbyid(relowner) from pg_class where oid = 'public.users'::regclass");
            expect(DB::scalar("select pg_has_role(?, ?, 'MEMBER')", [Roles::APP, $ownerName]))->toBeFalse()
                ->and($byName['users_identity_lookup']->roles)->toBe('{'.$ownerName.'}');
            expect($byName['user_select']->qual)->toContain($owner, 'EXISTS', 'm.user_id = users.id', 'm.company_id =', 'app.company_id')
                ->and($byName['users_identity_lookup']->roles)->not->toBe('{public}')
                ->and($byName['users_identity_lookup']->qual)->toBe('true');
        } else {
            expect($byName['user_select']->qual)->toBe($owner);
        }
    }
}
