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
use Tests\Support\Akce\VlozRadek;
use Tests\Support\AppendOnlyTables;
use Tests\Support\Firmy;
use Tests\Support\TechnickeLogy;
use Tests\Support\UserPolicyAssertions;

function vlozDoFirmy(Company $firma, string $table, array $row): void
{
    app(Actions::class)->run(Actor::system($firma->id), new VlozRadek($table, $row));
}

it('aplikace neběží pod rolí, která obchází RLS', function () {
    $role = DB::selectOne('select rolsuper, rolbypassrls from pg_roles where rolname = current_user');

    expect($role->rolsuper)->toBeFalse()->and($role->rolbypassrls)->toBeFalse();
});

it('bez kontextu firmy dotaz nic nevrátí a zápis selže', function () {
    [$a] = Firmy::dve();
    Firmy::clen($a, Firmy::user());

    expect(DB::table('memberships')->count())->toBe(0)
        ->and(DB::table('companies')->count())->toBe(0)
        ->and(Membership::query()->count())->toBe(0);

    expect(fn () => DB::table('memberships')->insert([
        'id' => (string) Str::uuid7(),
        'company_id' => $a->id,
        'user_id' => Firmy::user()->id,
        'role' => 'owner',
    ]))->toThrow(QueryException::class);
});

it('firma B na stejném spojení nevidí data firmy A', function () {
    [$a, $b] = Firmy::dve();
    Firmy::clen($a, Firmy::user());

    expect(CompanyContext::run($b->id, fn () => DB::table('memberships')->count()))->toBe(0)
        ->and(CompanyContext::run($a->id, fn () => DB::table('memberships')->count()))->toBe(1)
        ->and(CompanyContext::run($b->id, fn () => DB::table('companies')->pluck('id')->all()))->toBe([$b->id]);
});

it('firma A nezapíše záznam s company_id firmy B', function () {
    [$a, $b] = Firmy::dve();

    expect(fn () => vlozDoFirmy($a, 'memberships', [
        'id' => (string) Str::uuid7(),
        'company_id' => $b->id,
        'user_id' => Firmy::user()->id,
        'role' => 'owner',
    ]))->toThrow(QueryException::class);
});

it('zápis mimo Actions::run databáze odmítne i se správným kontextem firmy', function () {
    [$a] = Firmy::dve();

    expect(fn () => CompanyContext::run($a->id, fn () => DB::table('memberships')->insert([
        'id' => (string) Str::uuid7(),
        'company_id' => $a->id,
        'user_id' => Firmy::user()->id,
        'role' => 'owner',
    ])))->toThrow(QueryException::class);

    expect(fn () => CompanyContext::run($a->id, fn () => DB::table('companies')->where('id', $a->id)->update(['name' => 'Jiný'])))
        ->toThrow(QueryException::class);
});

it('app.company_id nastaví run jen na svém spojení a po skončení na něm nezůstane', function () {
    [$a] = Firmy::dve();
    $kontext = fn (string $spojeni) => DB::connection($spojeni)->scalar("select current_setting('app.company_id', true)");

    $uvnitr = CompanyContext::run($a->id, fn () => [
        'current' => CompanyContext::current(),
        Connections::APP => $kontext(Connections::APP),
        Connections::LOG => $kontext(Connections::LOG),
    ], Connections::LOG);

    expect($uvnitr)->toBe(['current' => $a->id, Connections::APP => '', Connections::LOG => $a->id])
        ->and($kontext(Connections::LOG))->toBeIn(['', null])
        ->and(CompanyContext::current())->toBeNull();
});

it('uvnitř run jde vnořit tutéž firmu, i na jiném spojení', function () {
    [$a] = Firmy::dve();

    $vnorene = CompanyContext::run($a->id, fn () => CompanyContext::actingFor($a->id, fn () => CompanyContext::run(
        $a->id,
        fn () => [CompanyContext::active(Connections::APP), CompanyContext::active(Connections::LOG)],
        Connections::LOG,
    )));

    expect($vnorene)->toBe([$a->id, $a->id]);
});

it('v kontextu firmy nejde přepnout na jinou firmu: actingFor ani run, na žádném spojení, v žádném směru', function () {
    [$a, $b] = Firmy::dve();
    $vRun = fn (Closure $prepnuti) => fn () => CompanyContext::run($a->id, $prepnuti);
    $vActingFor = fn (Closure $prepnuti) => fn () => CompanyContext::actingFor($a->id, $prepnuti);

    expect($vRun(fn () => CompanyContext::actingFor($b->id, fn () => null)))->toThrow(LogicException::class, 'přepnout nejde')
        ->and($vRun(fn () => CompanyContext::run($b->id, fn () => null)))->toThrow(LogicException::class, 'přepnout nejde')
        ->and($vRun(fn () => CompanyContext::run($b->id, fn () => null, Connections::LOG)))->toThrow(LogicException::class, 'přepnout nejde')
        ->and($vActingFor(fn () => CompanyContext::run($b->id, fn () => null)))->toThrow(LogicException::class, 'přepnout nejde')
        ->and($vActingFor(fn () => CompanyContext::actingFor($b->id, fn () => null)))->toThrow(LogicException::class, 'přepnout nejde')
        ->and(CompanyContext::current())->toBeNull();
});

it('actingFor řekne firmu bez transakce a bez app.company_id; run je zevnitř taky actingFor', function () {
    [$a] = Firmy::dve();

    $veActingFor = CompanyContext::actingFor($a->id, fn () => [
        'current' => CompanyContext::current(),
        'transakce' => DB::transactionLevel(),
        'app.company_id' => DB::scalar("select current_setting('app.company_id', true)"),
        'v run' => CompanyContext::run($a->id, fn () => [CompanyContext::current(), CompanyContext::active()]),
        'po run' => CompanyContext::current(),
    ]);

    // Feature testy běží v obalující transakci, proto úroveň 1, ne 0.
    expect($veActingFor)->toBe(['current' => $a->id, 'transakce' => 1, 'app.company_id' => '', 'v run' => [$a->id, $a->id], 'po run' => $a->id])
        ->and(CompanyContext::current())->toBeNull()
        ->and(fn () => CompanyContext::actingFor('neni-uuid', fn () => null))->toThrow(InvalidArgumentException::class)
        ->and(fn () => CompanyContext::active())->toThrow(LogicException::class, 'CompanyContext::run()');
});

it('firemní model čte jen v run na svém spojení: pod samotným actingFor ani v run jiného spojení netiše prázdno, ale chyba', function () {
    [$a] = Firmy::dve();
    Firmy::clen($a, Firmy::user());
    $clenu = fn () => Membership::query()->count();

    expect(CompanyContext::run($a->id, $clenu))->toBe(1)
        ->and($clenu())->toBe(0)
        ->and(fn () => CompanyContext::actingFor($a->id, $clenu))->toThrow(LogicException::class, 'CompanyContext::run() na spojení '.Connections::APP)
        ->and(fn () => CompanyContext::run($a->id, $clenu, Connections::LOG))->toThrow(LogicException::class, 'CompanyContext::run() na spojení '.Connections::APP)
        ->and(CompanyContext::run($a->id, fn () => CompanyContext::run($a->id, $clenu, Connections::LOG)))->toBe(1);
});

it('firmu čte jen run za ni: pod samotným actingFor chyba, bez kontextu nic, cizí firmu ani v run', function () {
    [$a, $b] = Firmy::dve();
    $najdi = fn (string $id) => fn () => Company::query()->find($id);

    expect(CompanyContext::run($a->id, $najdi($a->id))?->id)->toBe($a->id)
        ->and(CompanyContext::run($a->id, $najdi($b->id)))->toBeNull()
        ->and($najdi($a->id)())->toBeNull()
        ->and(fn () => CompanyContext::actingFor($a->id, $najdi($a->id)))->toThrow(LogicException::class, 'CompanyContext::run() na spojení '.Connections::APP);
});

it('pod samotným actingFor model nevytvoří, nezmění ani nesmaže', function () {
    [$a] = Firmy::dve();
    Firmy::clen($a, Firmy::user());
    $clenstvi = CompanyContext::run($a->id, fn () => Membership::query()->firstOrFail());
    $firma = CompanyContext::run($a->id, fn () => Company::query()->findOrFail($a->id));
    $veActingFor = fn (Closure $zapis) => fn () => CompanyContext::actingFor($a->id, $zapis);

    expect($veActingFor(fn () => $clenstvi->update(['role' => 'member'])))->toThrow(LogicException::class, 'CompanyContext::run()')
        ->and($veActingFor(fn () => $clenstvi->delete()))->toThrow(LogicException::class, 'CompanyContext::run()')
        ->and($veActingFor(fn () => Membership::query()->create(['user_id' => Firmy::user()->id, 'role' => 'member'])))->toThrow(LogicException::class, 'CompanyContext::run()')
        ->and($veActingFor(fn () => $firma->update(['name' => 'Přepsáno'])))->toThrow(LogicException::class, 'CompanyContext::run()')
        ->and($veActingFor(fn () => $firma->delete()))->toThrow(LogicException::class, 'CompanyContext::run()');
});

it('kontext po skončení transakce na spojení nezůstane', function () {
    [$a] = Firmy::dve();

    CompanyContext::run($a->id, fn () => null);

    expect(DB::scalar("select current_setting('app.company_id', true)"))->toBeIn(['', null])
        ->and(CompanyContext::current())->toBeNull();
});

it('po chybě uvnitř kontextu nezůstane kontext firmy pro další práci', function () {
    [$a, $b] = Firmy::dve();

    expect(fn () => vlozDoFirmy($a, 'memberships', [
        'id' => (string) Str::uuid7(),
        'company_id' => $b->id,
        'user_id' => Firmy::user()->id,
        'role' => 'owner',
    ]))->toThrow(QueryException::class);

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
                'user_id' => Firmy::user()->id,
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
    [$a] = Firmy::dve();
    Firmy::clen($a, Firmy::user());

    expect(fn () => CompanyContext::run($a->id, fn () => DB::table('memberships')->delete()))
        ->toThrow(QueryException::class);
});

it('složený cizí klíč odmítne odkaz na záznam jiné firmy', function () {
    $owner = Schema::connection(Connections::OWNER);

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
        CompanyTable::enableRls('test_rodice', connection: Connections::OWNER);
        CompanyTable::enableRls('test_deti', connection: Connections::OWNER);
    }

    [$a, $b] = Firmy::dve();
    $rodicA = (string) Str::uuid7();
    vlozDoFirmy($a, 'test_rodice', ['id' => $rodicA, 'company_id' => $a->id]);

    expect(fn () => vlozDoFirmy($b, 'test_deti', [
        'id' => (string) Str::uuid7(),
        'company_id' => $b->id,
        'rodic_id' => $rodicA,
    ]))->toThrow(QueryException::class);

    vlozDoFirmy($a, 'test_deti', [
        'id' => (string) Str::uuid7(),
        'company_id' => $a->id,
        'rodic_id' => $rodicA,
    ]);
    expect(CompanyContext::run($a->id, fn () => DB::table('test_deti')->count()))->toBe(1);
});

function assertTableIsolation(): void
{
    $tabulky = DB::select(<<<'SQL'
        select c.relname as tabulka,
               exists (select 1 from pg_attribute a where a.attrelid = c.oid and a.attname = 'company_id' and not a.attisdropped) as ma_firmu,
               exists (select 1 from pg_attribute a where a.attrelid = c.oid and a.attname = 'user_id' and not a.attisdropped) as ma_uzivatele,
               case when c.relname = 'companies' then 'id' else 'company_id' end as sloupec,
               c.relrowsecurity as zapnuta,
               c.relforcerowsecurity as vynucena,
               exists (select 1 from pg_trigger t where t.tgrelid = c.oid and t.tgname = 'require_action_for_delete' and t.tgenabled = 'O') as hlida_mazani,
               coalesce(json_agg(json_build_object('cmd', p.cmd, 'permissive', p.permissive, 'qual', p.qual, 'with_check', p.with_check) order by p.cmd)
                        filter (where p.policyname is not null), '[]') as politiky
        from pg_class c
        join pg_namespace n on n.oid = c.relnamespace and n.nspname = 'public'
        left join pg_policies p on p.schemaname = n.nspname and p.tablename = c.relname
        where c.relkind = 'r'
        group by c.oid, c.relname, c.relrowsecurity, c.relforcerowsecurity
        SQL);

    // Technické logy zapisuje aplikace mimo Actions::run (ADR 0035, CompanyTable::enableLogRls):
    // čtou se jen v kontextu firmy, zapisují bez příznaku akce a měnit ani mazat je aplikace nesmí.
    expect(array_column($tabulky, 'tabulka'))->toContain('companies', 'memberships', 'action_invocations', ...TechnickeLogy::TABULKY, ...AppendOnlyTables::TABLES);

    // Sdílené provozní tabulky bez firemních a uživatelských záznamů.
    $shared = [
        'migrations' => 'historie migrací frameworku',
        'cache' => 'cache frameworku',
        'cache_locks' => 'zámky cache',
        'queue_jobs' => 'fronta frameworku',
        'job_batches' => 'dávky fronty',
        'failed_jobs' => 'selhání fronty',
        'holidays' => 'sdílené referenční svátky',
        'event_consumers' => 'globální kurzory konzumentů',
    ];
    foreach ($tabulky as $t) {
        if (array_key_exists($t->tabulka, $shared)) {
            expect($t->zapnuta)->toBeFalse("{$t->tabulka}: výjimka nemá RLS");

            continue;
        }
        $userTable = $t->tabulka === 'users' || ($t->ma_uzivatele && ! $t->ma_firmu);
        if ($userTable) {
            expect($t->zapnuta)->toBeTrue("{$t->tabulka}: RLS vypnutá")
                ->and($t->vynucena)->toBeTrue("{$t->tabulka}: RLS není vynucená")
                ->and($t->hlida_mazani)->toBeTrue("{$t->tabulka}: chybí trigger");
            UserPolicyAssertions::check($t->tabulka);

            continue;
        }
        expect($t->tabulka === 'companies' || $t->ma_firmu)->toBeTrue("{$t->tabulka}: nezařazená tabulka");
        $kontext = "(NULLIF(current_setting('app.company_id'::text, true), ''::text))::uuid";
        $firma = "({$t->sloupec} = {$kontext})";
        $zapis = "({$firma} AND (({$t->sloupec})::text = current_setting('app.in_action'::text, true)))";

        expect($t->zapnuta)->toBeTrue("{$t->tabulka}: RLS vypnutá")
            ->and($t->vynucena)->toBeTrue("{$t->tabulka}: RLS není vynucená");

        if (in_array($t->tabulka, TechnickeLogy::TABULKY, true)) {
            expect($t->hlida_mazani)->toBeFalse("{$t->tabulka}: technický log nemá trigger proti mazání, mazat ho aplikace nesmí vůbec")
                ->and(json_decode($t->politiky, true))->toBe([
                    ['cmd' => 'INSERT', 'permissive' => 'PERMISSIVE', 'qual' => null, 'with_check' => "(NOT ({$t->sloupec} IS DISTINCT FROM {$kontext}))"],
                    ['cmd' => 'SELECT', 'permissive' => 'PERMISSIVE', 'qual' => $firma, 'with_check' => null],
                ], "{$t->tabulka}: technický log má jen čtení podle firmy a zápis podle kontextu");

            continue;
        }

        // Tabulky jen pro připisování (CompanyTable::appendOnly): čtení podle firmy, zápis jen
        // v akci; měnit a mazat aplikace nesmí vůbec, takže trigger proti mazání nemají.
        if (in_array($t->tabulka, AppendOnlyTables::TABLES, true)) {
            expect($t->hlida_mazani)->toBeFalse("{$t->tabulka}: tabulka jen pro připisování nemá trigger proti mazání")
                ->and(pravaNaTabulce(Roles::APP, $t->tabulka))->toBe(['select', 'insert'])
                ->and(json_decode($t->politiky, true))->toBe([
                    ['cmd' => 'INSERT', 'permissive' => 'PERMISSIVE', 'qual' => null, 'with_check' => $zapis],
                    ['cmd' => 'SELECT', 'permissive' => 'PERMISSIVE', 'qual' => $firma, 'with_check' => null],
                ], "{$t->tabulka}: tabulka jen pro připisování má jen čtení podle firmy a zápis v akci");

            continue;
        }

        $politiky = json_decode($t->politiky, true);
        if ($t->tabulka === 'memberships') {
            $vlastni = array_values(array_filter($politiky, fn ($p) => $p['cmd'] === 'SELECT' && str_contains($p['qual'], 'app.user_id')));
            expect($vlastni)->toHaveCount(1)
                ->and($vlastni[0]['qual'])->toBe("(user_id = (NULLIF(current_setting('app.user_id'::text, true), ''::text))::uuid)");
            $politiky = array_values(array_filter($politiky, fn ($p) => ! ($p['cmd'] === 'SELECT' && str_contains($p['qual'], 'app.user_id'))));
        }

        expect($t->hlida_mazani)->toBeTrue("{$t->tabulka}: chybí trigger proti mazání mimo akci")
            ->and($politiky)->toBe([
                ['cmd' => 'DELETE', 'permissive' => 'PERMISSIVE', 'qual' => $zapis, 'with_check' => null],
                ['cmd' => 'INSERT', 'permissive' => 'PERMISSIVE', 'qual' => null, 'with_check' => $zapis],
                ['cmd' => 'SELECT', 'permissive' => 'PERMISSIVE', 'qual' => $firma, 'with_check' => null],
                ['cmd' => 'UPDATE', 'permissive' => 'PERMISSIVE', 'qual' => $firma, 'with_check' => $zapis],
            ], "{$t->tabulka}: čekám přesně čtyři politiky");
    }
}

it('každá tabulka je zařazená a má očekávané ochrany', function () {
    assertTableIsolation();
});

it('stráž odmítne nezařazenou tabulku', function () {
    $owner = DB::connection(Connections::OWNER);
    $owner->statement('create table test_unclassified (id uuid primary key)');
    try {
        expect(fn () => assertTableIsolation())->toThrow(AssertionFailedError::class, 'nezařazená tabulka');
    } finally {
        $owner->statement('drop table test_unclassified');
    }
});

/**
 * @return list<string> práva role na tabulce, jak je vidí databáze
 */
function pravaNaTabulce(string $role, string $tabulka): array
{
    return array_keys(array_filter((array) DB::connection(Connections::OWNER)->selectOne(<<<'SQL'
        with r(role, tabulka) as (select ?::text, ?::text)
        select has_table_privilege(r.role, r.tabulka, 'SELECT') as "select",
               has_table_privilege(r.role, r.tabulka, 'INSERT') as "insert",
               has_table_privilege(r.role, r.tabulka, 'UPDATE') as "update",
               has_table_privilege(r.role, r.tabulka, 'DELETE') as "delete",
               has_table_privilege(r.role, r.tabulka, 'TRUNCATE') as "truncate",
               has_table_privilege(r.role, r.tabulka, 'REFERENCES') as "references",
               has_table_privilege(r.role, r.tabulka, 'TRIGGER') as "trigger"
        from r
        SQL, [$role, $tabulka])));
}

/**
 * Pustí kód v transakci vlastníka a vrátí ji: změny rolí a tabulek po testu nezůstanou.
 */
function vTransakciVlastnika(Closure $kod): void
{
    $owner = DB::connection(Connections::OWNER);
    $owner->beginTransaction();

    try {
        $kod($owner);
    } finally {
        $owner->rollBack();
    }
}

it('záznamy volání smí aplikace (i spojením logu) jen číst a zapisovat, retence jen číst a mazat', function () {
    $role = fn (string $spojeni) => DB::connection($spojeni)->scalar('select current_user');

    expect([$role(Connections::APP), $role(Connections::LOG), $role(Connections::RETENTION)])->toBe([Roles::APP, Roles::APP, Roles::RETENTION])
        ->and(pravaNaTabulce(Roles::APP, 'model_calls'))->toBe(['select', 'insert'])
        ->and(pravaNaTabulce(Roles::RETENTION, 'model_calls'))->toBe(['select', 'delete']);
});

it('enableLogRls nastaví práva celá, nezávisle na výchozích právech schématu', function () {
    vTransakciVlastnika(function (Connection $owner) {
        $owner->statement('create table test_technicky_log (id uuid primary key, company_id uuid)');

        // Výchozí práva schématu dají aplikaci na novou tabulku všechno.
        expect(pravaNaTabulce(Roles::APP, 'test_technicky_log'))->toBe(['select', 'insert', 'update', 'delete']);

        CompanyTable::enableLogRls('test_technicky_log', Connections::OWNER);

        expect(pravaNaTabulce(Roles::APP, 'test_technicky_log'))->toBe(['select', 'insert'])
            ->and(pravaNaTabulce(Roles::RETENTION, 'test_technicky_log'))->toBe(['select', 'delete']);
    });
});

it('enableLogRls bez založené role selže srozumitelně, bez přihlašovacích údajů retence', function () {
    vTransakciVlastnika(function (Connection $owner) {
        $owner->statement('create table test_technicky_log (id uuid primary key, company_id uuid)');
        $owner->statement('alter role '.Roles::RETENTION.' rename to test_chybejici_retence');
        config(['database.connections.'.Connections::RETENTION.'.username' => null]);

        expect(fn () => CompanyTable::enableLogRls('test_technicky_log', Connections::OWNER))
            ->toThrow(LogicException::class, 'potřebuje role '.Roles::RETENTION.': založ je podle docker/postgres/roles.sql');
    });
});

it('migrace odmítne nastavit práva, když se spojení přihlašuje k jiné roli, než které je dává', function (string $spojeni, string $role) {
    config(["database.connections.{$spojeni}.username" => 'nekdo_jiny']);

    expect(fn () => CompanyTable::enableLogRls('model_calls', Connections::OWNER))
        ->toThrow(LogicException::class, "dává práva roli {$role}, ale spojení {$spojeni} se přihlašuje jako nekdo_jiny");
})->with([
    'aplikace' => [Connections::APP, Roles::APP],
    'log' => [Connections::LOG, Roles::APP],
    'retence' => [Connections::RETENTION, Roles::RETENTION],
]);

it('uživatele spojení bere migrace po rozparsování DB_URL a prázdné jméno bere jako nevyplněné', function (array $nastaveni, ?string $chyba) {
    config($nastaveni);

    vTransakciVlastnika(function (Connection $owner) use ($chyba) {
        $owner->statement('create table test_technicky_log (id uuid primary key, company_id uuid)');
        $nastav = fn () => CompanyTable::enableLogRls('test_technicky_log', Connections::OWNER);

        $chyba === null
            ? expect($nastav())->toBeNull()
            : expect($nastav)->toThrow(LogicException::class, $chyba);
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
