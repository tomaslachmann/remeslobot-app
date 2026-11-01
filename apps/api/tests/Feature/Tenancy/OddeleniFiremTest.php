<?php

use App\Domain\Company\Company;
use App\Domain\Company\Membership;
use App\Models\User;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\CompanyTable;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Support\Firmy;

function clenstvi(Company $firma, User $uzivatel): Membership
{
    return CompanyContext::run($firma->id, fn () => Membership::query()->create([
        'user_id' => $uzivatel->id,
        'role' => 'owner',
    ]));
}

it('aplikace neběží pod rolí, která obchází RLS', function () {
    $role = DB::selectOne('select rolsuper, rolbypassrls from pg_roles where rolname = current_user');

    expect($role->rolsuper)->toBeFalse()->and($role->rolbypassrls)->toBeFalse();
});

it('bez kontextu firmy dotaz nic nevrátí a zápis selže', function () {
    [$a] = Firmy::dve();
    clenstvi($a, User::factory()->create());

    expect(DB::table('memberships')->count())->toBe(0)
        ->and(DB::table('companies')->count())->toBe(0)
        ->and(Membership::query()->count())->toBe(0);

    expect(fn () => DB::table('memberships')->insert([
        'id' => (string) Str::uuid7(),
        'company_id' => $a->id,
        'user_id' => User::factory()->create()->id,
        'role' => 'owner',
    ]))->toThrow(QueryException::class);
});

it('firma B na stejném spojení nevidí data firmy A', function () {
    [$a, $b] = Firmy::dve();
    clenstvi($a, User::factory()->create());

    expect(CompanyContext::run($b->id, fn () => DB::table('memberships')->count()))->toBe(0)
        ->and(CompanyContext::run($a->id, fn () => DB::table('memberships')->count()))->toBe(1)
        ->and(CompanyContext::run($b->id, fn () => DB::table('companies')->pluck('id')->all()))->toBe([$b->id]);
});

it('firma A nezapíše záznam s company_id firmy B', function () {
    [$a, $b] = Firmy::dve();

    expect(fn () => CompanyContext::run($a->id, fn () => DB::table('memberships')->insert([
        'id' => (string) Str::uuid7(),
        'company_id' => $b->id,
        'user_id' => User::factory()->create()->id,
        'role' => 'owner',
    ])))->toThrow(QueryException::class);
});

it('kontext po skončení transakce na spojení nezůstane', function () {
    [$a] = Firmy::dve();

    CompanyContext::run($a->id, fn () => null);

    expect(DB::scalar("select current_setting('app.company_id', true)"))->toBeIn(['', null])
        ->and(CompanyContext::current())->toBeNull();
});

it('po chybě uvnitř kontextu nezůstane kontext firmy pro další práci', function () {
    [$a, $b] = Firmy::dve();

    expect(fn () => CompanyContext::run($a->id, fn () => DB::table('memberships')->insert([
        'id' => (string) Str::uuid7(),
        'company_id' => $b->id,
        'user_id' => User::factory()->create()->id,
        'role' => 'owner',
    ])))->toThrow(QueryException::class);

    expect(CompanyContext::current())->toBeNull()
        ->and(DB::scalar("select current_setting('app.company_id', true)"))->toBeIn(['', null]);
});

it('chyba SQL, kterou callback sám zachytí, nenechá kontext firmy v procesu', function () {
    [$a, $b] = Firmy::dve();

    expect(fn () => CompanyContext::run($a->id, function () use ($a, $b) {
        try {
            DB::table('memberships')->insert([
                'id' => (string) Str::uuid7(),
                'company_id' => $b->id,
                'user_id' => User::factory()->create()->id,
                'role' => 'owner',
            ]);
        } catch (QueryException) {
            // zachycená chyba, callback pokračuje
        }

        return $a->id;
    }))->toThrow(QueryException::class);

    expect(CompanyContext::current())->toBeNull();
});

it('složený cizí klíč odmítne odkaz na záznam jiné firmy', function () {
    $owner = Schema::connection('pgsql_owner');

    if (! $owner->hasTable('test_rodice')) {
        $owner->create('test_rodice', function (Blueprint $table) {
            $table->uuid('id')->primary();
            CompanyTable::scope($table);
        });
        $owner->create('test_deti', function (Blueprint $table) {
            $table->uuid('id')->primary();
            CompanyTable::scope($table);
            CompanyTable::foreign($table, 'rodic_id', 'test_rodice');
        });
        CompanyTable::enableRls('test_rodice', connection: 'pgsql_owner');
        CompanyTable::enableRls('test_deti', connection: 'pgsql_owner');
    }

    [$a, $b] = Firmy::dve();
    $rodicA = (string) Str::uuid7();
    CompanyContext::run($a->id, fn () => DB::table('test_rodice')->insert(['id' => $rodicA, 'company_id' => $a->id]));

    expect(fn () => CompanyContext::run($b->id, fn () => DB::table('test_deti')->insert([
        'id' => (string) Str::uuid7(),
        'company_id' => $b->id,
        'rodic_id' => $rodicA,
    ])))->toThrow(QueryException::class);

    CompanyContext::run($a->id, fn () => DB::table('test_deti')->insert([
        'id' => (string) Str::uuid7(),
        'company_id' => $a->id,
        'rodic_id' => $rodicA,
    ]));
    expect(CompanyContext::run($a->id, fn () => DB::table('test_deti')->count()))->toBe(1);
});

it('každá firemní tabulka má vynucenou RLS s jedinou politikou pro firmu', function () {
    $tabulky = DB::select(<<<'SQL'
        select c.relname as tabulka,
               case when c.relname = 'companies' then 'id' else 'company_id' end as sloupec,
               c.relrowsecurity as zapnuta,
               c.relforcerowsecurity as vynucena,
               coalesce(json_agg(json_build_object('cmd', p.cmd, 'permissive', p.permissive, 'qual', p.qual, 'with_check', p.with_check))
                        filter (where p.policyname is not null), '[]') as politiky
        from pg_class c
        join pg_namespace n on n.oid = c.relnamespace and n.nspname = 'public'
        left join pg_policies p on p.schemaname = n.nspname and p.tablename = c.relname
        where c.relkind = 'r'
          and (c.relname = 'companies'
               or exists (select 1 from pg_attribute a where a.attrelid = c.oid and a.attname = 'company_id' and not a.attisdropped))
        group by c.relname, c.relrowsecurity, c.relforcerowsecurity
        SQL);

    expect(array_column($tabulky, 'tabulka'))->toContain('companies', 'memberships');

    foreach ($tabulky as $t) {
        $ocekavana = "({$t->sloupec} = (NULLIF(current_setting('app.company_id'::text, true), ''::text))::uuid)";

        expect($t->zapnuta)->toBeTrue("{$t->tabulka}: RLS vypnutá")
            ->and($t->vynucena)->toBeTrue("{$t->tabulka}: RLS není vynucená")
            ->and(json_decode($t->politiky, true))->toBe([
                ['cmd' => 'ALL', 'permissive' => 'PERMISSIVE', 'qual' => $ocekavana, 'with_check' => $ocekavana],
            ], "{$t->tabulka}: čekám jedinou politiku pro firmu");
    }
});
