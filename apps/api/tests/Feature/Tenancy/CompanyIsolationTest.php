<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Company\Company;
use App\Domain\Company\Membership;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\CompanyTable;
use App\Support\Tenancy\Connections;
use App\Support\Tenancy\Roles;
use App\Support\Tenancy\SharedTable;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PHPUnit\Framework\AssertionFailedError;
use Tests\Support\Actions\InsertRow;
use Tests\Support\Companies;
use Tests\Support\TableIsolationAssertions;
use Tests\Support\TablePrivileges;
use Tests\Support\UserPolicyAssertions;

function insertIntoCompany(Company $company, string $table, array $row): void
{
    app(Actions::class)->run(Actor::system($company->id), new InsertRow($table, $row));
}

it('aplikace neběží pod rolí, která obchází RLS', function () {
    $role = DB::selectOne('select rolsuper, rolbypassrls from pg_roles where rolname = current_user');

    expect($role->rolsuper)->toBeFalse()->and($role->rolbypassrls)->toBeFalse();
});

it('bez kontextu firmy dotaz nic nevrátí a zápis selže', function () {
    [$a] = Companies::two();
    Companies::addMember($a, Companies::user());

    expect(DB::table('memberships')->count())->toBe(0)
        ->and(DB::table('companies')->count())->toBe(0)
        ->and(Membership::query()->count())->toBe(0);

    expect(fn () => DB::table('memberships')->insert([
        'id' => (string) Str::uuid7(),
        'company_id' => $a->id,
        'user_id' => Companies::user()->id,
        'role' => 'owner',
    ]))->toThrow(QueryException::class);
});

it('firma B na stejném spojení nevidí data firmy A', function () {
    [$a, $b] = Companies::two();
    Companies::addMember($a, Companies::user());

    expect(CompanyContext::run($b->id, fn () => DB::table('memberships')->count()))->toBe(0)
        ->and(CompanyContext::run($a->id, fn () => DB::table('memberships')->count()))->toBe(1)
        ->and(CompanyContext::run($b->id, fn () => DB::table('companies')->pluck('id')->all()))->toBe([$b->id]);
});

it('firma A nezapíše záznam s company_id firmy B', function () {
    [$a, $b] = Companies::two();

    expect(fn () => insertIntoCompany($a, 'memberships', [
        'id' => (string) Str::uuid7(),
        'company_id' => $b->id,
        'user_id' => Companies::user()->id,
        'role' => 'owner',
    ]))->toThrow(QueryException::class);
});

it('zápis mimo Actions::run databáze odmítne i se správným kontextem firmy', function () {
    [$a] = Companies::two();

    expect(fn () => CompanyContext::run($a->id, fn () => DB::table('memberships')->insert([
        'id' => (string) Str::uuid7(),
        'company_id' => $a->id,
        'user_id' => Companies::user()->id,
        'role' => 'owner',
    ])))->toThrow(QueryException::class);

    expect(fn () => CompanyContext::run($a->id, fn () => DB::table('companies')->where('id', $a->id)->update(['name' => 'Jiný'])))
        ->toThrow(QueryException::class);
});

it('app.company_id nastaví run jen na svém spojení a po skončení na něm nezůstane', function () {
    [$a] = Companies::two();
    $context = fn (string $connection) => DB::connection($connection)->scalar("select current_setting('app.company_id', true)");

    $inside = CompanyContext::run($a->id, fn () => [
        'current' => CompanyContext::current(),
        Connections::APP => $context(Connections::APP),
        Connections::LOG => $context(Connections::LOG),
    ], Connections::LOG);

    expect($inside)->toBe(['current' => $a->id, Connections::APP => '', Connections::LOG => $a->id])
        ->and($context(Connections::LOG))->toBeIn(['', null])
        ->and(CompanyContext::current())->toBeNull();
});

it('uvnitř run jde vnořit tutéž firmu, i na jiném spojení', function () {
    [$a] = Companies::two();

    $nested = CompanyContext::run($a->id, fn () => CompanyContext::actingFor($a->id, fn () => CompanyContext::run(
        $a->id,
        fn () => [CompanyContext::active(Connections::APP), CompanyContext::active(Connections::LOG)],
        Connections::LOG,
    )));

    expect($nested)->toBe([$a->id, $a->id]);
});

it('v kontextu firmy nejde přepnout na jinou firmu: actingFor ani run, na žádném spojení, v žádném směru', function () {
    [$a, $b] = Companies::two();
    $inRun = fn (Closure $switch) => fn () => CompanyContext::run($a->id, $switch);
    $inActingFor = fn (Closure $switch) => fn () => CompanyContext::actingFor($a->id, $switch);

    expect($inRun(fn () => CompanyContext::actingFor($b->id, fn () => null)))->toThrow(LogicException::class, 'přepnout nejde')
        ->and($inRun(fn () => CompanyContext::run($b->id, fn () => null)))->toThrow(LogicException::class, 'přepnout nejde')
        ->and($inRun(fn () => CompanyContext::run($b->id, fn () => null, Connections::LOG)))->toThrow(LogicException::class, 'přepnout nejde')
        ->and($inActingFor(fn () => CompanyContext::run($b->id, fn () => null)))->toThrow(LogicException::class, 'přepnout nejde')
        ->and($inActingFor(fn () => CompanyContext::actingFor($b->id, fn () => null)))->toThrow(LogicException::class, 'přepnout nejde')
        ->and(CompanyContext::current())->toBeNull();
});

it('actingFor řekne firmu bez transakce a bez app.company_id; run je zevnitř taky actingFor', function () {
    [$a] = Companies::two();

    $inActingFor = CompanyContext::actingFor($a->id, fn () => [
        'current' => CompanyContext::current(),
        'transaction' => DB::transactionLevel(),
        'app.company_id' => DB::scalar("select current_setting('app.company_id', true)"),
        'in run' => CompanyContext::run($a->id, fn () => [CompanyContext::current(), CompanyContext::active()]),
        'after run' => CompanyContext::current(),
    ]);

    // Feature testy běží v obalující transakci, proto úroveň 1, ne 0.
    expect($inActingFor)->toBe(['current' => $a->id, 'transaction' => 1, 'app.company_id' => '', 'in run' => [$a->id, $a->id], 'after run' => $a->id])
        ->and(CompanyContext::current())->toBeNull()
        ->and(fn () => CompanyContext::actingFor('neni-uuid', fn () => null))->toThrow(InvalidArgumentException::class)
        ->and(fn () => CompanyContext::active())->toThrow(LogicException::class, 'CompanyContext::run()');
});

it('firemní model čte jen v run na svém spojení: pod samotným actingFor ani v run jiného spojení netiše prázdno, ale chyba', function () {
    [$a] = Companies::two();
    Companies::addMember($a, Companies::user());
    $memberCount = fn () => Membership::query()->count();

    expect(CompanyContext::run($a->id, $memberCount))->toBe(1)
        ->and($memberCount())->toBe(0)
        ->and(fn () => CompanyContext::actingFor($a->id, $memberCount))->toThrow(LogicException::class, 'CompanyContext::run() na spojení '.Connections::APP)
        ->and(fn () => CompanyContext::run($a->id, $memberCount, Connections::LOG))->toThrow(LogicException::class, 'CompanyContext::run() na spojení '.Connections::APP)
        ->and(CompanyContext::run($a->id, fn () => CompanyContext::run($a->id, $memberCount, Connections::LOG)))->toBe(1);
});

it('firmu čte jen run za ni: pod samotným actingFor chyba, bez kontextu nic, cizí firmu ani v run', function () {
    [$a, $b] = Companies::two();
    $find = fn (string $id) => fn () => Company::query()->find($id);

    expect(CompanyContext::run($a->id, $find($a->id))?->id)->toBe($a->id)
        ->and(CompanyContext::run($a->id, $find($b->id)))->toBeNull()
        ->and($find($a->id)())->toBeNull()
        ->and(fn () => CompanyContext::actingFor($a->id, $find($a->id)))->toThrow(LogicException::class, 'CompanyContext::run() na spojení '.Connections::APP);
});

it('pod samotným actingFor model nevytvoří, nezmění ani nesmaže', function () {
    [$a] = Companies::two();
    Companies::addMember($a, Companies::user());
    $membership = CompanyContext::run($a->id, fn () => Membership::query()->firstOrFail());
    $company = CompanyContext::run($a->id, fn () => Company::query()->findOrFail($a->id));
    $inActingFor = fn (Closure $write) => fn () => CompanyContext::actingFor($a->id, $write);

    expect($inActingFor(fn () => $membership->update(['role' => 'member'])))->toThrow(LogicException::class, 'CompanyContext::run()')
        ->and($inActingFor(fn () => $membership->delete()))->toThrow(LogicException::class, 'CompanyContext::run()')
        ->and($inActingFor(fn () => Membership::query()->create(['user_id' => Companies::user()->id, 'role' => 'member'])))->toThrow(LogicException::class, 'CompanyContext::run()')
        ->and($inActingFor(fn () => $company->update(['name' => 'Přepsáno'])))->toThrow(LogicException::class, 'CompanyContext::run()')
        ->and($inActingFor(fn () => $company->delete()))->toThrow(LogicException::class, 'CompanyContext::run()');
});

it('kontext po skončení transakce na spojení nezůstane', function () {
    [$a] = Companies::two();

    CompanyContext::run($a->id, fn () => null);

    expect(DB::scalar("select current_setting('app.company_id', true)"))->toBeIn(['', null])
        ->and(CompanyContext::current())->toBeNull();
});

it('po chybě uvnitř kontextu nezůstane kontext firmy pro další práci', function () {
    [$a, $b] = Companies::two();

    expect(fn () => insertIntoCompany($a, 'memberships', [
        'id' => (string) Str::uuid7(),
        'company_id' => $b->id,
        'user_id' => Companies::user()->id,
        'role' => 'owner',
    ]))->toThrow(QueryException::class);

    expect(CompanyContext::current())->toBeNull()
        ->and(DB::scalar("select current_setting('app.company_id', true)"))->toBeIn(['', null]);
});

it('chyba SQL, kterou callback sám zachytí, nenechá kontext firmy v procesu', function () {
    [$a, $b] = Companies::two();

    expect(fn () => CompanyContext::run($a->id, function () use ($a, $b) {
        try {
            DB::table('memberships')->insert([
                'id' => (string) Str::uuid7(),
                'company_id' => $b->id,
                'user_id' => Companies::user()->id,
                'role' => 'owner',
            ]);
        } catch (QueryException) {
            // zachycená chyba, callback pokračuje
        }

        return $a->id;
    }))->toThrow(QueryException::class);

    expect(CompanyContext::current())->toBeNull();
});

it('mazání mimo Actions::run skončí chybou, ne tichou nulou', function () {
    [$a] = Companies::two();
    Companies::addMember($a, Companies::user());

    expect(fn () => CompanyContext::run($a->id, fn () => DB::table('memberships')->delete()))
        ->toThrow(QueryException::class);
});

it('složený cizí klíč odmítne odkaz na záznam jiné firmy', function () {
    $owner = Schema::connection(Connections::OWNER);

    if (! $owner->hasTable('test_parents')) {
        $owner->create('test_parents', function (Blueprint $table) {
            $table->uuid('id')->primary();
            CompanyTable::scope($table);
        });
        $owner->create('test_children', function (Blueprint $table) {
            $table->uuid('id')->primary();
            CompanyTable::scope($table);
            CompanyTable::foreign($table, 'parent_id', 'test_parents');
        });
        CompanyTable::enableRls('test_parents', connection: Connections::OWNER);
        CompanyTable::enableRls('test_children', connection: Connections::OWNER);
    }

    [$a, $b] = Companies::two();
    $parentA = (string) Str::uuid7();
    insertIntoCompany($a, 'test_parents', ['id' => $parentA, 'company_id' => $a->id]);

    expect(fn () => insertIntoCompany($b, 'test_children', [
        'id' => (string) Str::uuid7(),
        'company_id' => $b->id,
        'parent_id' => $parentA,
    ]))->toThrow(QueryException::class);

    insertIntoCompany($a, 'test_children', [
        'id' => (string) Str::uuid7(),
        'company_id' => $a->id,
        'parent_id' => $parentA,
    ]);
    expect(CompanyContext::run($a->id, fn () => DB::table('test_children')->count()))->toBe(1);
});

it('každá tabulka je zařazená a má očekávané ochrany', function () {
    TableIsolationAssertions::check();
});

it('stráž odmítne nezařazenou tabulku', function () {
    $owner = DB::connection(Connections::OWNER);
    $owner->statement('create table test_unclassified (id uuid primary key)');
    try {
        expect(fn () => TableIsolationAssertions::check())->toThrow(AssertionFailedError::class, 'nezařazená tabulka');
    } finally {
        $owner->statement('drop table test_unclassified');
    }
});

/**
 * Pustí kód v transakci vlastníka a vrátí ji: změny rolí a tabulek po testu nezůstanou.
 */
function inOwnerTransaction(Closure $code): void
{
    $owner = DB::connection(Connections::OWNER);
    $owner->beginTransaction();

    try {
        $code($owner);
    } finally {
        $owner->rollBack();
    }
}

it('záznamy volání smí aplikace (i spojením logu) jen číst a zapisovat, retence jen číst a mazat', function () {
    $role = fn (string $connection) => DB::connection($connection)->scalar('select current_user');

    expect([$role(Connections::APP), $role(Connections::LOG), $role(Connections::RETENTION)])->toBe([Roles::APP, Roles::APP, Roles::RETENTION])
        ->and(TablePrivileges::for(Roles::APP, 'model_calls'))->toBe(['select', 'insert'])
        ->and(TablePrivileges::for(Roles::RETENTION, 'model_calls'))->toBe(['select', 'delete']);
});

it('enableLogRls nastaví práva celá, nezávisle na výchozích právech schématu', function () {
    inOwnerTransaction(function (Connection $owner) {
        $owner->statement('create table test_technical_log (id uuid primary key, company_id uuid)');

        // Výchozí práva schématu dají aplikaci na novou tabulku všechno.
        expect(TablePrivileges::for(Roles::APP, 'test_technical_log'))->toBe(['select', 'insert', 'update', 'delete']);

        CompanyTable::enableLogRls('test_technical_log', Connections::OWNER);

        expect(TablePrivileges::for(Roles::APP, 'test_technical_log'))->toBe(['select', 'insert'])
            ->and(TablePrivileges::for(Roles::RETENTION, 'test_technical_log'))->toBe(['select', 'delete']);
    });
});

it('enableLogRls bez založené role selže srozumitelně, bez přihlašovacích údajů retence', function () {
    inOwnerTransaction(function (Connection $owner) {
        $owner->statement('create table test_technical_log (id uuid primary key, company_id uuid)');
        $owner->statement('alter role '.Roles::RETENTION.' rename to test_chybejici_retence');
        config(['database.connections.'.Connections::RETENTION.'.username' => null]);

        expect(fn () => CompanyTable::enableLogRls('test_technical_log', Connections::OWNER))
            ->toThrow(LogicException::class, 'potřebuje role '.Roles::RETENTION.': založ je podle docker/postgres/roles.sql');
    });
});

it('migrace odmítne nastavit práva, když se spojení přihlašuje k jiné roli, než které je dává', function (string $connection, string $role) {
    config(["database.connections.{$connection}.username" => 'nekdo_jiny']);

    expect(fn () => CompanyTable::enableLogRls('model_calls', Connections::OWNER))
        ->toThrow(LogicException::class, "dává práva roli {$role}, ale spojení {$connection} se přihlašuje jako nekdo_jiny");
})->with([
    'aplikace' => [Connections::APP, Roles::APP],
    'log' => [Connections::LOG, Roles::APP],
    'retence' => [Connections::RETENTION, Roles::RETENTION],
]);

it('uživatele spojení bere migrace po rozparsování DB_URL a prázdné jméno bere jako nevyplněné', function (array $settings, ?string $error) {
    config($settings);

    inOwnerTransaction(function (Connection $owner) use ($error) {
        $owner->statement('create table test_technical_log (id uuid primary key, company_id uuid)');
        $set = fn () => CompanyTable::enableLogRls('test_technical_log', Connections::OWNER);

        $error === null
            ? expect($set())->toBeNull()
            : expect($set)->toThrow(LogicException::class, $error);
    });
})->with([
    'prázdné DB_RETENTION_USERNAME' => [['database.connections.'.Connections::RETENTION.'.username' => ''], null],
    'jen DB_URL bez DB_USERNAME' => [[
        'database.connections.'.Connections::APP.'.url' => 'pgsql://'.Roles::APP.':heslo@postgres:5432/remeslobot_test',
        'database.connections.'.Connections::APP.'.username' => 'root',
    ], null],
    'superuser v DB_URL a aplikace v DB_USERNAME' => [[
        'database.connections.'.Connections::LOG.'.url' => 'pgsql://remeslobot:heslo@postgres:5432/remeslobot_test',
        'database.connections.'.Connections::LOG.'.username' => Roles::APP,
    ], 'spojení '.Connections::LOG.' se přihlašuje jako remeslobot'],
]);

it('SharedTable::readOnlyForApp odmítne nastavit práva, když se aplikace přihlašuje k jiné roli', function () {
    config(['database.connections.'.Connections::APP.'.username' => 'nekdo_jiny']);

    expect(fn () => SharedTable::readOnlyForApp('holidays', Connections::OWNER))
        ->toThrow(LogicException::class, 'dává práva roli '.Roles::APP.', ale spojení '.Connections::APP.' se přihlašuje jako nekdo_jiny');
});

it('enableLogRls odmítne běžet pod rolí, které by odebrala práva, a řekne proč', function () {
    expect(fn () => CompanyTable::enableLogRls('model_calls', Connections::APP))
        ->toThrow(LogicException::class, '--database='.Connections::OWNER);
});

it('stráž odmítne pohled bez security_invoker', function () {
    $owner = DB::connection(Connections::OWNER);
    $owner->statement('create view test_unsafe_view as select id from users');
    try {
        expect(fn () => TableIsolationAssertions::check())->toThrow(AssertionFailedError::class, 'security_invoker');
    } finally {
        $owner->statement('drop view test_unsafe_view');
    }
});

it('stráž odmítne SECURITY DEFINER bez bezpečné search_path', function () {
    $owner = DB::connection(Connections::OWNER);
    $owner->statement("create function test_unsafe_function() returns integer language sql security definer as 'select 1'");
    try {
        expect(fn () => TableIsolationAssertions::check())->toThrow(AssertionFailedError::class, 'search_path');
    } finally {
        $owner->statement('drop function test_unsafe_function()');
    }
});

it('stráž odmítne rozšíření čtecí politiky uživatelů o OR true', function () {
    $owner = DB::connection(Connections::OWNER);
    $default = DB::getDefaultConnection();
    $owner->beginTransaction();
    try {
        $qual = $owner->scalar("select qual from pg_policies where tablename = 'users' and policyname = 'user_company_select'");
        $owner->statement("alter policy user_company_select on users using (({$qual}) OR true)");
        DB::setDefaultConnection(Connections::OWNER);
        $table = (object) ['table_name' => 'users', 'rls_enabled' => true, 'rls_forced' => true, 'user_delete_guard' => true];
        expect(fn () => UserPolicyAssertions::check($table))->toThrow(AssertionFailedError::class);
    } finally {
        DB::setDefaultConnection($default);
        $owner->rollBack();
    }
});
