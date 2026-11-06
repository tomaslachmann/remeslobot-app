<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Internal\Recording\ModelCall;
use App\Domain\Ai\Internal\Recording\ModelCallNotRecorded;
use App\Domain\Ai\Reply;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\ModelCallRecords;

/*
 * Retence záznamů volání modelu (ADR 0035, 0040): nejvýš 30 dní, čas určuje databáze, maže
 * plánovač pod retenční rolí, která obchází RLS, ale nic jiného nesmí.
 */

uses(CleanDatabase::class);

it('model:prune pod retenční rolí smaže prošlé záznamy napříč firmami a mladší nechá; čas bere z databáze', function () {
    [$a, $b] = Companies::two();
    FakeModel::swap(array_map(fn () => Reply::withText('ok'), range(1, 5)));
    ModelCallRecords::callFor($a, 'starý A');
    ModelCallRecords::callFor($b, 'starý B');
    ModelCallRecords::callEval('starý eval');
    ModelCallRecords::callFor($a, 'nový A');
    ModelCallRecords::callFor($b, 'nový B');

    // Čas záznamu určuje databáze; zestárnout ho jde jen vlastníkem, který obchází RLS.
    DB::connection(Connections::OWNER)->update(<<<'SQL'
        update model_calls set created_at = now() - interval '31 days', retain_until = now() - interval '1 day'
        where request->'messages'->0->'content'->0->>'text' like 'starý%'
        SQL);
    // Hodiny aplikace o rok pozadu: prošlé záznamy pozná jen podle času databáze.
    $this->travelTo(now()->subYear());

    $this->artisan('model:prune', ['--model' => [ModelCall::class]])->assertSuccessful();

    expect(ModelCallRecords::questions(ModelCallRecords::all()))->toEqualCanonicalizing(['nový A', 'nový B']);
});

it('databáze drží záznam nejvýš 30 dní: delší retenci odmítne a zápis se nahlásí', function () {
    $a = Companies::create('Hájek podlahy');
    Exceptions::fake();
    FakeModel::swap([Reply::withText('31 dní'), Reply::withText('30 dní')]);
    $owner = DB::connection(Connections::OWNER)->table('model_calls');

    config(['ai.calls.retention_days' => 31]);
    ModelCallRecords::callFor($a, '31 dní');
    config(['ai.calls.retention_days' => 30]);
    ModelCallRecords::callFor($a, '30 dní');

    expect(ModelCallRecords::questions(ModelCallRecords::all()))->toBe(['30 dní'])
        ->and(ModelCallRecords::retentionSeconds())->toBe(30 * 24 * 3600)
        ->and(fn () => $owner->insert(ModelCallRecords::row($a->id, ['retention_days' => 31])))->toThrow(QueryException::class, 'model_calls_retention')
        ->and(fn () => $owner->insert(ModelCallRecords::row($a->id, ['retention_days' => 0])))->toThrow(QueryException::class, 'model_calls_retention');
    Exceptions::assertReported(fn (ModelCallNotRecorded $e) => str_contains($e->getMessage(), '23514'));
});

it('čas záznamu a konec retence určí databáze; čas poslaný z aplikace ignoruje', function () {
    $a = Companies::create('Hájek podlahy');

    CompanyContext::run($a->id, fn () => DB::connection(Connections::LOG)->table('model_calls')->insert(ModelCallRecords::row($a->id, [
        'retention_days' => 2,
        'created_at' => '2099-01-01 00:00:00+00',
        'retain_until' => '2099-12-31 00:00:00+00',
    ])), Connections::LOG);

    // Sloupec má přesnost na sekundy, proto odchylka v absolutní hodnotě.
    $age = (float) DB::connection(Connections::RETENTION)->scalar('select abs(extract(epoch from clock_timestamp() - created_at)) from model_calls');

    expect($age)->toBeLessThan(60.0)
        ->and(ModelCallRecords::retentionSeconds())->toBe(2 * 24 * 3600);
});

// Hodinově: záznam tak zmizí nejvýš hodinu po konci retence (nejvýš 30 dní + 1 h, ADR 0040).
it('maže záznamy plánovačem každou hodinu', function () {
    $prune = collect(app(Schedule::class)->events())
        ->first(fn ($event) => str_contains((string) $event->command, 'model:prune') && str_contains((string) $event->command, 'ModelCall'));

    expect($prune)->not->toBeNull()
        ->and($prune->expression)->toBe('10 * * * *');
});

/**
 * Pásmo jako Europe/Prague (+1 h, v létě +2 h), jen letní čas začne dva dny po `$from` (čas
 * databáze): skutečná změna času je dvakrát do roka a 30 dní retence by ji většinou minulo.
 * Den v pravidle je POSIX `n` (od nuly, počítá i 29. únor), takže platí i v přestupném roce.
 */
function zoneWithDstInTwoDays(string $from = 'now()'): string
{
    $day = fn (string $offset) => (int) DB::scalar("select extract(doy from ({$from}) at time zone 'UTC' + interval '{$offset}')::int - 1");

    return sprintf('SEC-1SELC,%d,%d', $day('2 days'), $day('120 days'));
}

/**
 * Kolik sekund má 30 kalendářních dní od `$from` v pásmu `$zone`.
 */
function secondsOfThirtyCalendarDays(string $zone, string $from = 'now()'): int
{
    return (int) DB::transaction(function () use ($zone, $from) {
        DB::statement("set local time zone '{$zone}'");

        return DB::scalar("select extract(epoch from (({$from}) + interval '30 days') - ({$from}))");
    });
}

it('retence měří dny po 24 hodinách i přes změnu času v pásmu sezení', function () {
    $a = Companies::create('Hájek podlahy');
    $zone = zoneWithDstInTwoDays();
    $leapYear = "timestamptz '2028-12-29 12:00:00+00'";

    // Kontrola testu: kalendářní dny by v tomhle sezení měřily o hodinu méně, i na konci přestupného roku.
    expect(secondsOfThirtyCalendarDays($zone))->toBe(30 * 24 * 3600 - 3600)
        ->and(zoneWithDstInTwoDays($leapYear))->toStartWith('SEC-1SELC,365,')
        ->and(secondsOfThirtyCalendarDays(zoneWithDstInTwoDays($leapYear), $leapYear))->toBe(30 * 24 * 3600 - 3600);

    CompanyContext::run($a->id, function () use ($zone, $a) {
        $log = DB::connection(Connections::LOG);
        $log->statement("set local time zone '{$zone}'");
        $log->table('model_calls')->insert(ModelCallRecords::row($a->id, ['retention_days' => 30]));
    }, Connections::LOG);

    expect(ModelCallRecords::retentionSeconds())->toBe(30 * 24 * 3600);
});

it('všechna spojení do PostgreSQL mají sezení v UTC', function () {
    $zones = array_map(
        fn (string $connection) => DB::connection($connection)->scalar('show timezone'),
        [Connections::APP, Connections::LOG, Connections::OWNER, Connections::RETENTION],
    );

    expect($zones)->toBe(['UTC', 'UTC', 'UTC', 'UTC']);
});

it('retenční role obchází RLS, ale není superuser ani vlastník a smí jen číst a mazat záznamy volání', function () {
    $retention = DB::connection(Connections::RETENTION);
    $role = $retention->selectOne(<<<'SQL'
        select r.rolsuper, r.rolbypassrls,
               pg_has_role(current_user, (select tableowner from pg_tables where schemaname = 'public' and tablename = 'model_calls'), 'MEMBER') as owner,
               has_table_privilege('model_calls', 'SELECT') as reads,
               has_table_privilege('model_calls', 'DELETE') as deletes,
               has_table_privilege('model_calls', 'INSERT') as inserts,
               has_table_privilege('model_calls', 'UPDATE') as updates,
               has_table_privilege('model_calls', 'TRUNCATE') as truncates,
               has_table_privilege('memberships', 'SELECT') as reads_memberships
        from pg_roles r where r.rolname = current_user
        SQL);

    expect((array) $role)->toBe([
        'rolsuper' => false,
        'rolbypassrls' => true,
        'owner' => false,
        'reads' => true,
        'deletes' => true,
        'inserts' => false,
        'updates' => false,
        'truncates' => false,
        'reads_memberships' => false,
    ]);
});

it('retenční spojení bez role selže srozumitelně až při použití, ne při startu aplikace', function () {
    $backup = [$_SERVER['DB_RETENTION_USERNAME'] ?? null, $_ENV['DB_RETENTION_USERNAME'] ?? null, getenv('DB_RETENTION_USERNAME')];
    unset($_SERVER['DB_RETENTION_USERNAME'], $_ENV['DB_RETENTION_USERNAME']);
    putenv('DB_RETENTION_USERNAME');

    try {
        $connection = (require config_path('database.php'))['connections'][Connections::RETENTION];
    } finally {
        [$server, $env, $process] = $backup;
        if ($server !== null) {
            $_SERVER['DB_RETENTION_USERNAME'] = $server;
        }
        if ($env !== null) {
            $_ENV['DB_RETENTION_USERNAME'] = $env;
        }
        if ($process !== false) {
            putenv("DB_RETENTION_USERNAME={$process}");
        }
    }

    $retention = function (array $settings): void {
        config(['database.connections.'.Connections::RETENTION => $settings]);
        DB::purge(Connections::RETENTION);
    };
    $original = config('database.connections.'.Connections::RETENTION);

    try {
        $retention($connection);

        expect($connection['username'])->toBeNull()
            ->and(fn () => DB::connection(Connections::RETENTION))->toThrow(LogicException::class, 'DB_RETENTION_USERNAME');
    } finally {
        // Úklid po testu maže přes retenční spojení.
        $retention($original);
    }
});
