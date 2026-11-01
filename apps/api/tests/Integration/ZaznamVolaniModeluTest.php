<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Internal\ModelCall;
use App\Domain\Ai\Message;
use App\Domain\Ai\Model;
use App\Domain\Ai\ModelFailed;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Ai\Usage;
use App\Domain\Company\Company;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\CistaDatabaze;
use Tests\Support\Firmy;

/*
 * Záznam volání modelu se zapisuje vlastním spojením a commituje nezávisle na volajícím
 * (ADR 0035), proto se ověřuje po skutečném commitu. Číst všechny záznamy včetně evalů
 * (bez firmy) smí jen retenční role, aplikace vidí jen záznamy firmy v kontextu.
 */

uses(CistaDatabaze::class);

function zavolej(string $text = 'Kolik stojí výměna baterie?', string $purpose = 'test'): Reply
{
    return app(Model::class)->reply(new Prompt(system: 'Jsi parťák řemeslníka.', messages: [Message::user($text)], purpose: $purpose));
}

function zavolejZa(Company $firma, string $text = 'Kolik stojí výměna baterie?'): Reply
{
    return CompanyContext::run($firma->id, fn () => zavolej($text));
}

/**
 * @return Collection<int, stdClass>
 */
function vsechnyZaznamy(): Collection
{
    return DB::connection('pgsql_retention')->table('model_calls')->orderBy('id')->get();
}

/**
 * @return list<string|null>
 */
function dotazyVZaznamech(Collection $zaznamy): array
{
    return $zaznamy->map(fn (stdClass $zaznam) => json_decode($zaznam->request, true)['messages'][0]['content'][0]['text'])->values()->all();
}

/**
 * @return array<string, mixed>
 */
function radekZaznamu(?string $companyId): array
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
        'created_at' => now(),
        'retain_until' => now()->addDay(),
    ];
}

it('zaznamená každé volání: firmu z kontextu, vstup, výstup, model, latenci, tokeny a cenu', function () {
    $a = Firmy::vytvor('Hájek podlahy');
    config(['ai.model' => 'eu.anthropic.claude-sonnet-5-5', 'ai.calls.retention_days' => 7]);
    FakeModel::swap([Reply::withText('Jsem AI.', new Usage(inputTokens: 1000, outputTokens: 200, cacheReadTokens: 500))]);
    $this->freezeTime();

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
        // 1000 × 2,2 + 200 × 11 + 500 × 0,22 = 4510 µUSD
        ->and($call->cost_microusd)->toBe(4510)
        ->and($call->latency_ms)->toBeGreaterThanOrEqual(0)
        ->and($call->first_text_ms)->not->toBeNull()
        ->and($call->retain_until)->toStartWith(now()->addDays(7)->format('Y-m-d H:i:s'));
});

it('volání mimo firmu (eval) zaznamená bez firmy, i selhání, a výjimku pošle dál', function () {
    FakeModel::swap([fn () => throw ModelFailed::because('poskytovatel nedostupný')]);

    expect(fn () => zavolej())->toThrow(ModelFailed::class, 'poskytovatel nedostupný');

    $call = vsechnyZaznamy()->sole();
    expect($call->company_id)->toBeNull()
        ->and($call->status)->toBe('failed')
        ->and($call->error)->toBe('poskytovatel nedostupný')
        ->and($call->response)->toBeNull()
        ->and($call->cost_microusd)->toBeNull();
});

it('model mimo ceník zaznamená bez ceny', function () {
    config(['ai.model' => 'nejaky-jiny-model']);
    FakeModel::swap([Reply::withText('Ahoj', new Usage(inputTokens: 10, outputTokens: 5))]);

    zavolej();

    expect(vsechnyZaznamy()->sole()->cost_microusd)->toBeNull();
});

it('záznam selhání přežije rollback transakce volajícího', function () {
    $a = Firmy::vytvor('Hájek podlahy');
    FakeModel::swap([fn () => throw ModelFailed::because('poskytovatel nedostupný')]);

    expect(fn () => zavolejZa($a))->toThrow(ModelFailed::class);

    expect(vsechnyZaznamy()->map(fn (stdClass $zaznam) => [$zaznam->company_id, $zaznam->status])->all())
        ->toBe([[$a->id, 'failed']]);
});

it('firma B nevidí záznamy firmy A a bez kontextu aplikace nevidí žádné', function () {
    [$a, $b] = Firmy::dve();
    FakeModel::swap([Reply::withText('a'), Reply::withText('b'), Reply::withText('eval')]);
    zavolejZa($a, 'dotaz A');
    zavolejZa($b, 'dotaz B');
    zavolej('eval');

    $vidi = fn (Company $firma) => CompanyContext::run($firma->id, fn () => dotazyVZaznamech(ModelCall::query()->toBase()->get()), 'pgsql_log');

    expect($vidi($a))->toBe(['dotaz A'])
        ->and($vidi($b))->toBe(['dotaz B'])
        ->and(ModelCall::query()->count())->toBe(0)
        ->and(vsechnyZaznamy())->toHaveCount(3);
});

it('aplikace zapíše záznam jen za firmu v kontextu, bez kontextu jen bez firmy', function () {
    [$a, $b] = Firmy::dve();
    $log = DB::connection('pgsql_log');

    expect(fn () => CompanyContext::run($a->id, fn () => $log->table('model_calls')->insert(radekZaznamu($b->id)), 'pgsql_log'))
        ->toThrow(QueryException::class)
        ->and(fn () => $log->table('model_calls')->insert(radekZaznamu($a->id)))
        ->toThrow(QueryException::class)
        ->and(fn () => CompanyContext::run($a->id, fn () => $log->table('model_calls')->insert(radekZaznamu(null)), 'pgsql_log'))
        ->toThrow(QueryException::class);

    expect(vsechnyZaznamy())->toHaveCount(0);
});

it('aplikační role záznamy nezmění ani nesmaže, ani ve vlastní firmě: chyba, ne tichá nula', function () {
    $a = Firmy::vytvor('Hájek podlahy');
    FakeModel::swap([Reply::withText('ok')]);
    zavolejZa($a);
    $vKontextu = fn (Closure $zmena) => fn () => CompanyContext::run($a->id, fn () => $zmena(DB::connection('pgsql_log')->table('model_calls')), 'pgsql_log');

    expect($vKontextu(fn ($zaznamy) => $zaznamy->update(['status' => 'failed'])))->toThrow(QueryException::class, 'permission denied')
        ->and($vKontextu(fn ($zaznamy) => $zaznamy->delete()))->toThrow(QueryException::class, 'permission denied')
        ->and(vsechnyZaznamy()->sole()->status)->toBe('ok');
});

it('model:prune pod retenční rolí smaže prošlé záznamy napříč firmami a mladší nechá', function () {
    [$a, $b] = Firmy::dve();
    config(['ai.calls.retention_days' => 30]);
    FakeModel::swap(array_map(fn () => Reply::withText('ok'), range(1, 5)));

    $this->travelTo(now()->subDays(31));
    zavolejZa($a, 'starý A');
    zavolejZa($b, 'starý B');
    zavolej('starý eval');
    $this->travelBack();
    zavolejZa($a, 'nový A');
    zavolejZa($b, 'nový B');

    $this->artisan('model:prune', ['--model' => [ModelCall::class]])->assertSuccessful();

    expect(dotazyVZaznamech(vsechnyZaznamy()))->toEqualCanonicalizing(['nový A', 'nový B']);
});

it('retenční role obchází RLS, ale není superuser ani vlastník a smí jen číst a mazat záznamy volání', function () {
    $retence = DB::connection('pgsql_retention');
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
