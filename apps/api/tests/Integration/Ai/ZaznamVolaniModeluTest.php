<?php

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Internal\ModelCall;
use App\Domain\Ai\Internal\ModelCallNotRecorded;
use App\Domain\Ai\Message;
use App\Domain\Ai\Model;
use App\Domain\Ai\ModelFailed;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Ai\Usage;
use App\Domain\Company\Company;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Tests\Support\CistaDatabaze;
use Tests\Support\Firmy;

/*
 * Záznam volání modelu se zapisuje vlastním spojením a commituje nezávisle na volajícím
 * (ADR 0035), proto se ověřuje po skutečném commitu. Číst všechny záznamy včetně evalů
 * (bez firmy) smí jen retenční role, aplikace vidí jen záznamy firmy v kontextu.
 */

uses(CistaDatabaze::class);

function dotaz(string $text = 'Kolik stojí výměna baterie?', string $purpose = 'test'): Prompt
{
    return new Prompt(system: 'Jsi parťák řemeslníka.', messages: [Message::user($text)], purpose: $purpose);
}

function zavolejZa(Company $firma, string $text = 'Kolik stojí výměna baterie?'): Reply
{
    return zavolejModelZa($firma, dotaz($text));
}

function zavolejEval(string $text = 'Kolik stojí výměna baterie?'): Reply
{
    return app(Model::class)->reply(dotaz($text, Prompt::PURPOSE_EVAL));
}

/**
 * @return Collection<int, stdClass>
 */
function vsechnyZaznamy(): Collection
{
    return DB::connection(Connections::RETENTION)->table('model_calls')->orderBy('id')->get();
}

/**
 * @return list<string|null>
 */
function dotazyVZaznamech(Collection $zaznamy): array
{
    return $zaznamy->map(fn (object $zaznam) => (is_string($zaznam->request) ? json_decode($zaznam->request, true) : $zaznam->request)['messages'][0]['content'][0]['text'])->values()->all();
}

/**
 * Kolik sekund drží záznam: `retain_until - created_at`.
 */
function sekundRetence(?string $kde = null): int
{
    return (int) DB::connection(Connections::RETENTION)->scalar('select extract(epoch from retain_until - created_at) from model_calls'.($kde === null ? '' : " where {$kde}"));
}

/**
 * @return array<string, mixed>
 */
function radekZaznamu(?string $companyId, array $zmeny = []): array
{
    return [
        'id' => (string) Str::uuid7(),
        'company_id' => $companyId,
        'purpose' => 'test',
        'provider' => 'fake',
        'model' => 'fake',
        'status' => 'ok',
        'request' => '{}',
        'latency_ms' => 1,
        'retention_days' => 30,
        ...$zmeny,
    ];
}

it('zaznamená každé volání: firmu z actingFor, vstup, výstup, model, latenci, tokeny a cenu', function () {
    $a = Firmy::vytvor('Hájek podlahy');
    config(['ai.model' => 'eu.anthropic.claude-sonnet-5-5', 'ai.calls.retention_days' => 7]);
    FakeModel::swap([Reply::withText('Jsem AI.', new Usage(inputTokens: 1000, outputTokens: 200, cacheReadTokens: 500))]);

    zavolejZa($a, 'Dobrý den');

    $call = vsechnyZaznamy()->sole();

    expect($call->company_id)->toBe($a->id)
        ->and($call->purpose)->toBe('test')
        ->and($call->provider)->toBe('fake')
        ->and($call->model)->toBe('eu.anthropic.claude-sonnet-5-5')
        ->and($call->status)->toBe('ok')
        ->and($call->stop_reason)->toBe('end_turn')
        ->and(json_decode($call->request, true)['messages'][0]['content'][0]['text'])->toBe('Dobrý den')
        ->and(json_decode($call->response, true)['content'][0]['text'])->toBe('Jsem AI.')
        ->and($call->input_tokens)->toBe(1000)
        ->and($call->output_tokens)->toBe(200)
        ->and($call->cache_read_tokens)->toBe(500)
        // 1000 × 2,2 + 200 × 11 + 500 × 0,11 (čtení z cache 0,05× vstupu) = 4455 µUSD
        ->and($call->cost_microusd)->toBe(4455)
        ->and($call->latency_ms)->toBeGreaterThanOrEqual(0)
        ->and($call->first_text_ms)->not->toBeNull()
        ->and($call->retention_days)->toBe(7)
        ->and(sekundRetence())->toBe(7 * 24 * 3600);
});

it('volání v actingFor firmy (mimo run) zapíše záznam za firmu a hlavní spojení během něj nedrží transakci', function () {
    $a = Firmy::vytvor('Hájek podlahy');
    $behemVolani = null;
    FakeModel::swap([function () use (&$behemVolani) {
        $behemVolani = [
            'hlavní' => DB::connection(Connections::APP)->transactionLevel(),
            'log' => DB::connection(Connections::LOG)->transactionLevel(),
        ];

        return Reply::withText('ok');
    }]);

    zavolejZa($a);

    expect($behemVolani)->toBe(['hlavní' => 0, 'log' => 0])
        ->and(vsechnyZaznamy()->sole()->company_id)->toBe($a->id)
        ->and(DB::connection(Connections::LOG)->transactionLevel())->toBe(0);
});

it('eval zaznamená bez firmy, i selhání, a výjimku pošle dál', function () {
    FakeModel::swap([fn () => throw ModelFailed::because('poskytovatel nedostupný')]);

    expect(fn () => zavolejEval())->toThrow(ModelFailed::class, 'poskytovatel nedostupný');

    $call = vsechnyZaznamy()->sole();
    expect($call->company_id)->toBeNull()
        ->and($call->purpose)->toBe(Prompt::PURPOSE_EVAL)
        ->and($call->status)->toBe('failed')
        ->and($call->error)->toBe('poskytovatel nedostupný')
        ->and($call->response)->toBeNull()
        ->and($call->cost_microusd)->toBeNull();
});

it('záznam bez firmy smí být jen eval: aplikace odmítne volat a databáze odmítne zapsat', function () {
    $fake = FakeModel::swap([Reply::withText('ok')]);
    $vlastnik = DB::connection(Connections::OWNER)->table('model_calls');

    expect(fn () => app(Model::class)->reply(dotaz()))->toThrow(LogicException::class, 'Bez firmy smí jen eval')
        ->and($fake->prompts())->toBe([])
        // Vlastník obchází RLS, check platí i pro něj.
        ->and(fn () => $vlastnik->insert(radekZaznamu(null)))->toThrow(QueryException::class, 'model_calls_company_or_eval');

    $vlastnik->insert(radekZaznamu(null, ['purpose' => Prompt::PURPOSE_EVAL]));

    expect(vsechnyZaznamy()->pluck('purpose')->all())->toBe([Prompt::PURPOSE_EVAL]);
});

it('model mimo ceník zaznamená bez ceny', function () {
    $a = Firmy::vytvor('Hájek podlahy');
    config(['ai.model' => 'nejaky-jiny-model']);
    FakeModel::swap([Reply::withText('Ahoj', new Usage(inputTokens: 10, outputTokens: 5))]);

    zavolejZa($a);

    expect(vsechnyZaznamy()->sole()->cost_microusd)->toBeNull();
});

it('záznam selhání přežije rollback transakce volajícího', function () {
    $a = Firmy::vytvor('Hájek podlahy');
    FakeModel::swap([fn () => throw ModelFailed::because('poskytovatel nedostupný')]);

    expect(fn () => CompanyContext::run($a->id, fn () => app(Model::class)->reply(dotaz())))->toThrow(ModelFailed::class);

    expect(vsechnyZaznamy()->map(fn (stdClass $zaznam) => [$zaznam->company_id, $zaznam->status])->all())
        ->toBe([[$a->id, 'failed']]);
});

it('aplikace čte záznamy hlavním spojením v kontextu firmy: firma B nevidí záznamy A, bez kontextu nevidí žádné', function () {
    [$a, $b] = Firmy::dve();
    FakeModel::swap([Reply::withText('a'), Reply::withText('b'), Reply::withText('eval')]);
    zavolejZa($a, 'dotaz A');
    zavolejZa($b, 'dotaz B');
    zavolejEval('eval');

    $vidi = fn (Company $firma) => CompanyContext::run($firma->id, fn () => dotazyVZaznamech(ModelCall::query()->get()));

    expect($vidi($a))->toBe(['dotaz A'])
        ->and($vidi($b))->toBe(['dotaz B'])
        ->and(CompanyContext::run($a->id, fn () => ModelCall::query()->count()))->toBe(1)
        ->and((new ModelCall)->getConnectionName())->toBeNull()
        ->and(ModelCall::query()->count())->toBe(0)
        ->and(vsechnyZaznamy())->toHaveCount(3);
});

it('aplikace zapíše záznam jen za firmu v kontextu, bez kontextu jen bez firmy', function () {
    [$a, $b] = Firmy::dve();
    $log = DB::connection(Connections::LOG);

    expect(fn () => CompanyContext::run($a->id, fn () => $log->table('model_calls')->insert(radekZaznamu($b->id)), Connections::LOG))
        ->toThrow(QueryException::class)
        ->and(fn () => $log->table('model_calls')->insert(radekZaznamu($a->id)))
        ->toThrow(QueryException::class)
        ->and(fn () => CompanyContext::run($a->id, fn () => $log->table('model_calls')->insert(radekZaznamu(null, ['purpose' => Prompt::PURPOSE_EVAL])), Connections::LOG))
        ->toThrow(QueryException::class);

    expect(vsechnyZaznamy())->toHaveCount(0);
});

it('aplikační role záznamy nezmění ani nesmaže, ani ve vlastní firmě: chyba, ne tichá nula', function () {
    $a = Firmy::vytvor('Hájek podlahy');
    FakeModel::swap([Reply::withText('ok')]);
    zavolejZa($a);
    $vKontextu = fn (Closure $zmena) => fn () => CompanyContext::run($a->id, fn () => $zmena(DB::table('model_calls')));

    expect($vKontextu(fn ($zaznamy) => $zaznamy->update(['status' => 'failed'])))->toThrow(QueryException::class, 'permission denied')
        ->and($vKontextu(fn ($zaznamy) => $zaznamy->delete()))->toThrow(QueryException::class, 'permission denied')
        ->and(vsechnyZaznamy()->sole()->status)->toBe('ok');
});

it('smazání firmy smaže i její záznamy volání, přes RLS i bez práva aplikace mazat log', function () {
    [$a, $b] = Firmy::dve();
    FakeModel::swap([Reply::withText('a'), Reply::withText('b')]);
    zavolejZa($a, 'dotaz A');
    zavolejZa($b, 'dotaz B');

    // Mazání firmy zatím nemá akci (výmaz, ADR 0040). Tady jako uvnitř akce: aplikační role,
    // kontext a příznak akce. Záznamy příkazů firmy mají restrict, mažou se ručně. Události
    // aplikace mazat nesmí vůbec (ADR 0038), tady je maže vlastník jako budoucí výmaz.
    DB::connection(Connections::OWNER)->transaction(function (Connection $owner) use ($a) {
        $owner->select("select set_config('app.company_id', ?, true), set_config('app.in_action', ?, true)", [$a->id, $a->id]);
        $owner->table('domain_events')->where('company_id', $a->id)->delete();
    });
    CompanyContext::run($a->id, function () use ($a) {
        DB::select("select set_config('app.in_action', ?, true)", [$a->id]);
        DB::table('action_invocations')->delete();
        DB::table('companies')->where('id', $a->id)->delete();
    });

    expect(dotazyVZaznamech(vsechnyZaznamy()))->toBe(['dotaz B']);
});

it('model:prune pod retenční rolí smaže prošlé záznamy napříč firmami a mladší nechá; čas bere z databáze', function () {
    [$a, $b] = Firmy::dve();
    FakeModel::swap(array_map(fn () => Reply::withText('ok'), range(1, 5)));
    zavolejZa($a, 'starý A');
    zavolejZa($b, 'starý B');
    zavolejEval('starý eval');
    zavolejZa($a, 'nový A');
    zavolejZa($b, 'nový B');

    // Čas záznamu určuje databáze; zestárnout ho jde jen vlastníkem, který obchází RLS.
    DB::connection(Connections::OWNER)->update(<<<'SQL'
        update model_calls set created_at = now() - interval '31 days', retain_until = now() - interval '1 day'
        where request->'messages'->0->'content'->0->>'text' like 'starý%'
        SQL);
    // Hodiny aplikace o rok pozadu: prošlé záznamy pozná jen podle času databáze.
    $this->travelTo(now()->subYear());

    $this->artisan('model:prune', ['--model' => [ModelCall::class]])->assertSuccessful();

    expect(dotazyVZaznamech(vsechnyZaznamy()))->toEqualCanonicalizing(['nový A', 'nový B']);
});

it('databáze drží záznam nejvýš 30 dní: delší retenci odmítne a zápis se nahlásí', function () {
    $a = Firmy::vytvor('Hájek podlahy');
    Exceptions::fake();
    FakeModel::swap([Reply::withText('31 dní'), Reply::withText('30 dní')]);
    $vlastnik = DB::connection(Connections::OWNER)->table('model_calls');

    config(['ai.calls.retention_days' => 31]);
    zavolejZa($a, '31 dní');
    config(['ai.calls.retention_days' => 30]);
    zavolejZa($a, '30 dní');

    expect(dotazyVZaznamech(vsechnyZaznamy()))->toBe(['30 dní'])
        ->and(sekundRetence())->toBe(30 * 24 * 3600)
        ->and(fn () => $vlastnik->insert(radekZaznamu($a->id, ['retention_days' => 31])))->toThrow(QueryException::class, 'model_calls_retention')
        ->and(fn () => $vlastnik->insert(radekZaznamu($a->id, ['retention_days' => 0])))->toThrow(QueryException::class, 'model_calls_retention');
    Exceptions::assertReported(fn (ModelCallNotRecorded $e) => str_contains($e->getMessage(), '23514'));
});

it('čas záznamu a konec retence určí databáze; čas poslaný z aplikace ignoruje', function () {
    $a = Firmy::vytvor('Hájek podlahy');

    CompanyContext::run($a->id, fn () => DB::connection(Connections::LOG)->table('model_calls')->insert(radekZaznamu($a->id, [
        'retention_days' => 2,
        'created_at' => '2099-01-01 00:00:00+00',
        'retain_until' => '2099-12-31 00:00:00+00',
    ])), Connections::LOG);

    // Sloupec má přesnost na sekundy, proto odchylka v absolutní hodnotě.
    $stari = (float) DB::connection(Connections::RETENTION)->scalar('select abs(extract(epoch from clock_timestamp() - created_at)) from model_calls');

    expect($stari)->toBeLessThan(60.0)
        ->and(sekundRetence())->toBe(2 * 24 * 3600);
});

/**
 * Pásmo jako Europe/Prague (+1 h, v létě +2 h), jen letní čas začne dva dny po `$od` (čas
 * databáze): skutečná změna času je dvakrát do roka a 30 dní retence by ji většinou minulo.
 * Den v pravidle je POSIX `n` (od nuly, počítá i 29. únor), takže platí i v přestupném roce.
 */
function pasmoSLetnimCasemZaDvaDny(string $od = 'now()'): string
{
    $den = fn (string $posun) => (int) DB::scalar("select extract(doy from ({$od}) at time zone 'UTC' + interval '{$posun}')::int - 1");

    return sprintf('SEC-1SELC,%d,%d', $den('2 days'), $den('120 days'));
}

/**
 * Kolik sekund má 30 kalendářních dní od `$od` v pásmu `$pasmo`.
 */
function sekundTricetiKalendarnichDni(string $pasmo, string $od = 'now()'): int
{
    return (int) DB::transaction(function () use ($pasmo, $od) {
        DB::statement("set local time zone '{$pasmo}'");

        return DB::scalar("select extract(epoch from (({$od}) + interval '30 days') - ({$od}))");
    });
}

it('retence měří dny po 24 hodinách i přes změnu času v pásmu sezení', function () {
    $a = Firmy::vytvor('Hájek podlahy');
    $pasmo = pasmoSLetnimCasemZaDvaDny();
    $prestupny = "timestamptz '2028-12-29 12:00:00+00'";

    // Kontrola testu: kalendářní dny by v tomhle sezení měřily o hodinu méně, i na konci přestupného roku.
    expect(sekundTricetiKalendarnichDni($pasmo))->toBe(30 * 24 * 3600 - 3600)
        ->and(pasmoSLetnimCasemZaDvaDny($prestupny))->toStartWith('SEC-1SELC,365,')
        ->and(sekundTricetiKalendarnichDni(pasmoSLetnimCasemZaDvaDny($prestupny), $prestupny))->toBe(30 * 24 * 3600 - 3600);

    CompanyContext::run($a->id, function () use ($pasmo, $a) {
        $log = DB::connection(Connections::LOG);
        $log->statement("set local time zone '{$pasmo}'");
        $log->table('model_calls')->insert(radekZaznamu($a->id, ['retention_days' => 30]));
    }, Connections::LOG);

    expect(sekundRetence())->toBe(30 * 24 * 3600);
});

it('všechna spojení do PostgreSQL mají sezení v UTC', function () {
    $pasma = array_map(
        fn (string $spojeni) => DB::connection($spojeni)->scalar('show timezone'),
        [Connections::APP, Connections::LOG, Connections::OWNER, Connections::RETENTION],
    );

    expect($pasma)->toBe(['UTC', 'UTC', 'UTC', 'UTC']);
});

it('zápis záznamu nečeká věčně na zámek volajícího: po lock_timeout se nahlásí a odpověď se vrátí', function () {
    $a = Firmy::vytvor('Hájek podlahy');
    Exceptions::fake();
    FakeModel::swap([Reply::withText('ok')]);
    $timeout = 'database.connections.'.Connections::LOG.'.server_options.lock_timeout';
    $vychozi = config($timeout);

    expect($vychozi)->toBe('5s')
        ->and(DB::connection(Connections::LOG)->scalar('show lock_timeout'))->toBe('5s');

    config([$timeout => '200ms']);
    DB::purge(Connections::LOG);

    try {
        // Zamčená firma: cizí klíč záznamu čeká na zámek, který drží tentýž proces.
        $odpoved = CompanyContext::run($a->id, function () use ($a) {
            Company::query()->lockForUpdate()->findOrFail($a->id);

            return app(Model::class)->reply(dotaz())->text();
        });
    } finally {
        config([$timeout => $vychozi]);
        DB::purge(Connections::LOG);
    }

    expect($odpoved)->toBe('ok')
        ->and(vsechnyZaznamy())->toHaveCount(0);
    Exceptions::assertReported(fn (ModelCallNotRecorded $e) => str_contains($e->getMessage(), '55P03'));
});

it('zápis záznamu v transakci, která firmu zakládá, nečeká: firmu ještě nevidí, hned selže na cizím klíči a nahlásí se', function () {
    Exceptions::fake();
    FakeModel::swap([Reply::withText('ok')]);
    $id = (string) Str::uuid7();
    $zalozAZavolej = new class implements Action
    {
        public function handle(ActionContext $context): array
        {
            Company::query()->forceCreate(['id' => $context->companyId(), 'slug' => 'nova-'.Str::lower(Str::random(4)), 'name' => 'Nová firma']);

            return ['odpoved' => app(Model::class)->reply(dotaz())->text()];
        }
    };

    $zacatek = hrtime(true);
    $vysledek = app(Actions::class)->run(Actor::system($id), $zalozAZavolej);
    $sekund = (hrtime(true) - $zacatek) / 1e9;

    // `lock_timeout` logu je 5 s; zápis na něj nečekal.
    expect($vysledek->data)->toBe(['odpoved' => 'ok'])
        ->and($sekund)->toBeLessThan(2.0)
        ->and(vsechnyZaznamy())->toHaveCount(0);
    Exceptions::assertReported(fn (ModelCallNotRecorded $e) => str_contains($e->getMessage(), '23503'));
});

it('eval report má latenci a cenu ze stejného měření jako záznam volání', function () {
    $reports = storage_path('framework/testing/evals-'.uniqid());
    config(['ai.evals.reports' => $reports, 'ai.model' => 'eu.anthropic.claude-haiku-5-5']);
    FakeModel::swap([function () {
        usleep(5_000);

        return Reply::withToolCall('preda_remeslnikovi', ['shrnuti' => 'x'], text: 'Dobrý den, jsem AI.', usage: new Usage(inputTokens: 1000, outputTokens: 100));
    }]);

    try {
        $this->artisan('evals:run')->assertSuccessful();
        $report = json_decode((string) file_get_contents(glob($reports.'/*.json')[0]), true);
    } finally {
        File::deleteDirectory($reports);
    }

    $zaznam = vsechnyZaznamy()->sole();
    expect($report['cases'][0])->toMatchArray(['latency_ms' => $zaznam->latency_ms, 'cost_microusd' => $zaznam->cost_microusd])
        ->and($zaznam->cost_microusd)->toBe(165);
});

it('retenční role obchází RLS, ale není superuser ani vlastník a smí jen číst a mazat záznamy volání', function () {
    $retence = DB::connection(Connections::RETENTION);
    $role = $retence->selectOne(<<<'SQL'
        select r.rolsuper, r.rolbypassrls,
               pg_has_role(current_user, (select tableowner from pg_tables where schemaname = 'public' and tablename = 'model_calls'), 'MEMBER') as vlastnik,
               has_table_privilege('model_calls', 'SELECT') as cte,
               has_table_privilege('model_calls', 'DELETE') as maze,
               has_table_privilege('model_calls', 'INSERT') as zapisuje,
               has_table_privilege('model_calls', 'UPDATE') as meni,
               has_table_privilege('model_calls', 'TRUNCATE') as vyprazdni,
               has_table_privilege('memberships', 'SELECT') as cte_firemni
        from pg_roles r where r.rolname = current_user
        SQL);

    expect((array) $role)->toBe([
        'rolsuper' => false,
        'rolbypassrls' => true,
        'vlastnik' => false,
        'cte' => true,
        'maze' => true,
        'zapisuje' => false,
        'meni' => false,
        'vyprazdni' => false,
        'cte_firemni' => false,
    ]);
});

it('retenční spojení bez role selže srozumitelně až při použití, ne při startu aplikace', function () {
    $zaloha = [$_SERVER['DB_RETENTION_USERNAME'] ?? null, $_ENV['DB_RETENTION_USERNAME'] ?? null, getenv('DB_RETENTION_USERNAME')];
    unset($_SERVER['DB_RETENTION_USERNAME'], $_ENV['DB_RETENTION_USERNAME']);
    putenv('DB_RETENTION_USERNAME');

    try {
        $spojeni = (require config_path('database.php'))['connections'][Connections::RETENTION];
    } finally {
        [$server, $env, $proces] = $zaloha;
        if ($server !== null) {
            $_SERVER['DB_RETENTION_USERNAME'] = $server;
        }
        if ($env !== null) {
            $_ENV['DB_RETENTION_USERNAME'] = $env;
        }
        if ($proces !== false) {
            putenv("DB_RETENTION_USERNAME={$proces}");
        }
    }

    $retence = function (array $nastaveni): void {
        config(['database.connections.'.Connections::RETENTION => $nastaveni]);
        DB::purge(Connections::RETENTION);
    };
    $puvodni = config('database.connections.'.Connections::RETENTION);

    try {
        $retence($spojeni);

        expect($spojeni['username'])->toBeNull()
            ->and(fn () => DB::connection(Connections::RETENTION))->toThrow(LogicException::class, 'DB_RETENTION_USERNAME');
    } finally {
        // Úklid po testu maže přes retenční spojení.
        $retence($puvodni);
    }
});
