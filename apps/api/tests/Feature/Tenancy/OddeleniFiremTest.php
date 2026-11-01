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

it('každá tabulka s company_id má zapnutou a vynucenou RLS s politikou pro čtení i zápis', function () {
    $bezOchrany = DB::select(<<<'SQL'
        select c.relname
        from pg_class c
        join pg_namespace n on n.oid = c.relnamespace and n.nspname = 'public'
        where c.relkind = 'r'
          and exists (select 1 from pg_attribute a where a.attrelid = c.oid and a.attname = 'company_id' and not a.attisdropped)
          and not (
            c.relrowsecurity and c.relforcerowsecurity
            and exists (select 1 from pg_policies p where p.tablename = c.relname and p.qual is not null and p.with_check is not null)
          )
        SQL);

    expect(array_column($bezOchrany, 'relname'))->toBe([]);
});
