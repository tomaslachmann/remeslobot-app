<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Internal\Recording\ModelCall;
use App\Domain\Ai\Internal\Spending\CallSpend;
use App\Domain\Ai\Internal\Spending\CompanySpendDay;
use App\Domain\Ai\Message;
use App\Domain\Ai\ModelFailed;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Ai\Thinking;
use App\Domain\Ai\Usage;
use App\Domain\Company\Company;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use App\Support\Tenancy\Roles;
use App\Support\Time\Timezone;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Tests\Support\Actions\InsideAction;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanySpends;
use Tests\Support\ModelCallRecords;
use Tests\Support\TablePrivileges;

/*
 * Agregát útraty firmy (#233, návrh §1.6): co se do něj přičte a co ho nesmí změnit. Zapisuje se
 * vlastním spojením a commituje nezávisle na volajícím, proto se ověřuje po skutečném commitu.
 */

uses(CleanDatabase::class);

const SPEND_ANTHROPIC_URL = 'https://api.anthropic.com/v1/messages';

function companyAt(string $name, string $timezone): Company
{
    $company = Companies::create($name);
    DB::connection(Connections::OWNER)->table('companies')->where('id', $company->id)->update(['timezone' => $timezone]);

    return $company;
}

function companyToday(string $timezone): string
{
    return DB::connection(Connections::OWNER)->selectOne('select (now() at time zone ?)::date::text as day', [$timezone])->day;
}

it('sečte cenu volání za firmu, den firmy a režim; firmy se nemíchají', function () {
    [$a, $b] = Companies::two();
    config(['ai.model' => 'claude-sonnet-5-5']);
    FakeModel::swap([
        Reply::withText('a1', new Usage(inputTokens: 1000, outputTokens: 200)),
        Reply::withText('a2', new Usage(inputTokens: 500)),
        Reply::withText('b', new Usage(outputTokens: 100)),
    ]);

    ModelCallRecords::callFor($a);
    ModelCallRecords::callFor($a);
    ModelCallRecords::callFor($b);

    $spend = CompanySpends::of($a)->sole();

    // 1000 × 2 + 200 × 10 = 4000 µUSD; 500 × 2 = 1000 µUSD
    expect($spend->cost_microusd)->toBe(5000)
        // Volání mimo tah se vede pod svým účelem (#1135).
        ->and($spend->mode)->toBe('test')
        ->and($spend->local_date)->toBe(companyToday('Europe/Prague'))
        ->and([$spend->estimated_calls, $spend->unknown_usage_calls])->toBe([0, 0])
        ->and(CompanySpends::costOf($b))->toBe(1000);
});

it('den útraty je den firmy v jejím pásmu, ne v UTC', function () {
    // Pásma daleko od sebe: v každém okamžiku mají jiné datum.
    $east = companyAt('Východ', 'Pacific/Kiritimati');
    $west = companyAt('Západ', 'Pacific/Pago_Pago');
    FakeModel::swap([Reply::withText('v', new Usage(inputTokens: 10)), Reply::withText('z', new Usage(inputTokens: 10))]);

    ModelCallRecords::callFor($east);
    ModelCallRecords::callFor($west);

    expect(CompanySpends::of($east)->sole()->local_date)->toBe(companyToday('Pacific/Kiritimati'))
        ->and(CompanySpends::of($west)->sole()->local_date)->toBe(companyToday('Pacific/Pago_Pago'))
        ->and(companyToday('Pacific/Kiritimati'))->not->toBe(companyToday('Pacific/Pago_Pago'));
});

it('den útraty sedí s Timezone::localDate() na přechodu času a u půlnoci firmy (#758)', function (string $timezone, string $instant, string $day) {
    $company = companyAt('Hájek podlahy', $timezone);
    $spend = new CallSpend(700, estimated: false, unknownUsage: false, unpricedModel: false, mode: 'tradesman');

    CompanyContext::run($company->id, fn () => CompanySpendDay::add($spend, $instant), Connections::LOG);

    expect(CompanySpends::of($company)->sole()->local_date)->toBe($day)
        ->and((string) Timezone::fromStored($timezone)->localDate(new DateTimeImmutable($instant)))->toBe($day);
})->with([
    'Praha, poslední vteřina dne před letním časem' => ['Europe/Prague', '2026-03-28T22:59:59Z', '2026-03-28'],
    'Praha, půlnoc dne přechodu na letní čas' => ['Europe/Prague', '2026-03-28T23:00:00Z', '2026-03-29'],
    'Praha, vteřina před skokem na letní čas' => ['Europe/Prague', '2026-03-29T00:59:59Z', '2026-03-29'],
    'Praha, skok na letní čas' => ['Europe/Prague', '2026-03-29T01:00:00Z', '2026-03-29'],
    'Praha, poslední vteřina dne v letním čase' => ['Europe/Prague', '2026-03-29T21:59:59Z', '2026-03-29'],
    'Praha, půlnoc po přechodu na letní čas' => ['Europe/Prague', '2026-03-29T22:00:00Z', '2026-03-30'],
    'Praha, poslední vteřina dne před zimním časem' => ['Europe/Prague', '2026-10-24T21:59:59Z', '2026-10-24'],
    'Praha, půlnoc dne přechodu na zimní čas' => ['Europe/Prague', '2026-10-24T22:00:00Z', '2026-10-25'],
    'Praha, vteřina před návratem na zimní čas' => ['Europe/Prague', '2026-10-25T00:59:59Z', '2026-10-25'],
    'Praha, návrat na zimní čas' => ['Europe/Prague', '2026-10-25T01:00:00Z', '2026-10-25'],
    'Praha, poslední vteřina dne v zimním čase' => ['Europe/Prague', '2026-10-25T22:59:59Z', '2026-10-25'],
    'Praha, půlnoc po přechodu na zimní čas' => ['Europe/Prague', '2026-10-25T23:00:00Z', '2026-10-26'],
    'Havana, před skokem o půlnoci' => ['America/Havana', '2026-03-08T04:59:59Z', '2026-03-07'],
    'Havana, půlnoc na letní čas neexistuje' => ['America/Havana', '2026-03-08T05:00:00Z', '2026-03-08'],
    'Havana, před návratem přes půlnoc' => ['America/Havana', '2026-11-01T04:59:59Z', '2026-11-01'],
    'Havana, návrat přes půlnoc zůstává týž den' => ['America/Havana', '2026-11-01T05:00:00Z', '2026-11-01'],
    'pásmo za datovou hranicí' => ['Pacific/Kiritimati', '2026-07-01T09:59:59Z', '2026-07-01'],
    'pásmo za datovou hranicí o půlnoci' => ['Pacific/Kiritimati', '2026-07-01T10:00:00Z', '2026-07-02'],
]);

it('režim tahu je část klíče: útrata jiného režimu téhož dne má vlastní řádek (#196)', function () {
    $a = Companies::create('Hájek podlahy');
    config(['ai.model' => 'claude-sonnet-5-5']);
    FakeModel::swap([Reply::withText('ok', new Usage(inputTokens: 1000))]);
    ModelCallRecords::callFor($a);
    $watcher = new CallSpend(700, estimated: false, unknownUsage: false, unpricedModel: false, mode: 'watcher:background');

    CompanyContext::run($a->id, fn () => CompanySpendDay::add($watcher), Connections::LOG);

    expect(CompanySpends::of($a)->pluck('cost_microusd', 'mode')->all())
        ->toBe(['test' => 2000, 'watcher:background' => 700]);
});

it('útrata volání v tahu jde pod režim z promptu, mimo tah pod účel volání (#1135)', function () {
    $a = Companies::create('Hájek podlahy');
    config(['ai.model' => 'claude-sonnet-5-5']);
    FakeModel::swap([
        Reply::withText('w', new Usage(inputTokens: 500)),
        Reply::withText('c', new Usage(inputTokens: 1000)),
        Reply::withText('q', new Usage(inputTokens: 100)),
    ]);

    callModelFor($a, new Prompt('', [Message::user('Ahoj')], Prompt::PURPOSE_TURN, mode: 'watcher'));
    callModelFor($a, new Prompt('', [Message::user('Ahoj')], Prompt::PURPOSE_TURN, mode: 'customer'));
    callModelFor($a, ModelCallRecords::prompt(purpose: 'quarantine'));

    expect(CompanySpends::of($a)->pluck('cost_microusd', 'mode')->all())
        ->toBe(['customer' => 2000, 'quarantine' => 200, 'watcher' => 1000]);
});

it('účel volání o 33–64 znacích (šířka `model_calls.purpose`) jde do útraty pod sebe (#1135)', function (int $length) {
    $a = Companies::create('Hájek podlahy');
    config(['ai.model' => 'claude-sonnet-5-5']);
    FakeModel::swap([Reply::withText('ok', new Usage(inputTokens: 1000))]);
    $purpose = str_repeat('x', $length);

    callModelFor($a, ModelCallRecords::prompt(purpose: $purpose));

    expect(CompanySpends::of($a)->pluck('cost_microusd', 'mode')->all())->toBe([$purpose => 2000])
        ->and(ModelCallRecords::all())->toHaveCount(1);
})->with([33, 64]);

it('eval bez firmy se do útraty firmy nepočítá', function () {
    FakeModel::swap([Reply::withText('eval', new Usage(inputTokens: 1000))]);

    ModelCallRecords::callEval();

    expect(ModelCallRecords::all())->toHaveCount(1)
        ->and(CompanySpends::table()->count())->toBe(0);
});

it('částečná útrata přerušeného streamu dojde do téhož agregátu (#206)', function () {
    $a = Companies::create('Hájek podlahy');
    config(['ai.driver' => 'anthropic', 'ai.model' => 'claude-haiku-5-5', 'ai.anthropic.api_key' => 'test-key', 'ai.anthropic.max_retries' => 0]);
    Http::fake([SPEND_ANTHROPIC_URL => Http::response(sse([
        ['type' => 'message_start', 'message' => ['usage' => ['input_tokens' => 1000, 'output_tokens' => 1]]],
        ['type' => 'message_delta', 'delta' => ['stop_reason' => null], 'usage' => ['output_tokens' => 200]],
        ['type' => 'error', 'error' => ['message' => 'stream se přerušil']],
    ]), 200, ['Content-Type' => 'text/event-stream'])]);

    expect(fn () => ModelCallRecords::callFor($a))->toThrow(ModelFailed::class, 'stream se přerušil');

    $call = ModelCallRecords::all()->sole();
    $spend = CompanySpends::of($a)->sole();

    // 1000 × 0,1 + 200 × 0,5 = 200 µUSD
    expect($call->usage_state)->toBe('partial')
        ->and($spend->cost_microusd)->toBe(200)
        ->and((int) $call->cost_microusd)->toBe($spend->cost_microusd)
        ->and([$spend->estimated_calls, $spend->unknown_usage_calls])->toBe([0, 0]);
});

it('přerušení před usage: v součtu nula, ale počítadlo ji odliší od skutečné nuly, bez alarmu', function () {
    $a = Companies::create('Hájek podlahy');
    config(['ai.driver' => 'anthropic', 'ai.model' => 'claude-haiku-5-5', 'ai.anthropic.api_key' => 'test-key', 'ai.anthropic.max_retries' => 0]);
    Log::spy();
    Http::fake([SPEND_ANTHROPIC_URL => Http::response(sse([['type' => 'error', 'error' => ['message' => 'bez usage']]]), 200, ['Content-Type' => 'text/event-stream'])]);

    expect(fn () => ModelCallRecords::callFor($a))->toThrow(ModelFailed::class);

    $spend = CompanySpends::of($a)->sole();

    expect(ModelCallRecords::all()->sole()->cost_microusd)->toBeNull()
        ->and([$spend->cost_microusd, $spend->estimated_calls, $spend->unknown_usage_calls])->toBe([0, 0, 1]);
    Log::shouldNotHaveReceived('critical');
});

it('přerušený stream s nahlášenou nulou je skutečná nula, ne neznámá útrata (#206)', function () {
    $a = Companies::create('Hájek podlahy');
    config(['ai.driver' => 'anthropic', 'ai.model' => 'claude-haiku-5-5', 'ai.anthropic.api_key' => 'test-key', 'ai.anthropic.max_retries' => 0]);
    Http::fake([SPEND_ANTHROPIC_URL => Http::response(sse([
        ['type' => 'message_start', 'message' => ['usage' => ['input_tokens' => 0, 'output_tokens' => 0]]],
        ['type' => 'error', 'error' => ['message' => 'nulová usage']],
    ]), 200, ['Content-Type' => 'text/event-stream'])]);

    expect(fn () => ModelCallRecords::callFor($a))->toThrow(ModelFailed::class);

    $spend = CompanySpends::of($a)->sole();

    expect([$spend->cost_microusd, $spend->estimated_calls, $spend->unknown_usage_calls])->toBe([0, 0, 0]);
});

it('dokončená odpověď bez usage není přesná nula: počítadla ji odliší a sečtou', function () {
    $a = Companies::create('Hájek podlahy');
    config(['ai.model' => 'claude-haiku-5-5']);
    Log::spy();
    FakeModel::swap([Reply::withText('a'), Reply::withText('b')]);

    ModelCallRecords::callFor($a);
    ModelCallRecords::callFor($a);

    $spend = CompanySpends::of($a)->sole();

    expect([$spend->cost_microusd, $spend->estimated_calls, $spend->unknown_usage_calls])->toBe([0, 0, 2]);
    Log::shouldNotHaveReceived('critical');
});

it('dokončená odpověď s kterýmkoli druhem tokenů není neznámá útrata', function (Usage $usage, int $cost) {
    $a = Companies::create('Hájek podlahy');
    config(['ai.model' => 'claude-sonnet-5-5']);
    FakeModel::swap([Reply::withText('ok', $usage)]);

    ModelCallRecords::callFor($a);

    $spend = CompanySpends::of($a)->sole();

    expect([$spend->cost_microusd, $spend->unknown_usage_calls])->toBe([$cost, 0]);
})->with([
    'jen vstup' => [new Usage(inputTokens: 1000), 2000],
    'jen výstup' => [new Usage(outputTokens: 1000), 10000],
    'jen čtení cache' => [new Usage(cacheReadTokens: 1000), 100],
    'jen zápis do krátké cache' => [new Usage(cacheWriteShortTokens: 1000), 2500],
    'jen zápis do dlouhé cache' => [new Usage(cacheWriteLongTokens: 1000), 4000],
]);

it('Mistral bez usage ve streamu: útrata je neznámá, ne přesná nula', function () {
    $a = Companies::create('Hájek podlahy');
    config(['ai.driver' => 'mistral', 'ai.model' => 'mistral-small-2603', 'ai.mistral.api_key' => 'test-key']);
    $stream = 'data: '.json_encode(['choices' => [['index' => 0, 'delta' => ['content' => 'Ahoj'], 'finish_reason' => 'stop']]], JSON_THROW_ON_ERROR)."\n\ndata: [DONE]\n\n";
    Http::fake(['https://api.eu.mistral.ai/v1/chat/completions' => Http::response($stream, 200, ['Content-Type' => 'text/event-stream'])]);

    callModelFor($a, new Prompt('', [Message::user('Ahoj')], 'test', thinking: Thinking::Off));

    $spend = CompanySpends::of($a)->sole();

    expect([$spend->cost_microusd, $spend->estimated_calls, $spend->unknown_usage_calls])->toBe([0, 0, 1]);
});

it('varování dekodéru zůstane varováním, alarm provozovateli nespustí', function () {
    $a = Companies::create('Hájek podlahy');
    config(['ai.driver' => 'mistral', 'ai.model' => 'mistral-small-2603', 'ai.mistral.api_key' => 'test-key']);
    Log::spy();
    $stream = 'data: '.json_encode(['choices' => [['index' => 0, 'delta' => ['content' => 'Ahoj'], 'finish_reason' => 'nova_pricina']], 'usage' => ['prompt_tokens' => 1000, 'completion_tokens' => 0]], JSON_THROW_ON_ERROR)."\n\ndata: [DONE]\n\n";
    Http::fake(['https://api.eu.mistral.ai/v1/chat/completions' => Http::response($stream, 200, ['Content-Type' => 'text/event-stream'])]);

    callModelFor($a, new Prompt('', [Message::user('Ahoj')], 'test', thinking: Thinking::Off));

    Log::shouldHaveReceived('warning')->once();
    Log::shouldNotHaveReceived('critical');
});

it('záznam i útrata jsou v jedné transakci: když selže útrata, nezůstane ani záznam', function () {
    $a = Companies::create('Hájek podlahy');
    Exceptions::fake();
    FakeModel::swap([Reply::withText('ok', new Usage(inputTokens: 1000))]);
    $owner = DB::connection(Connections::OWNER);
    $owner->statement('alter table company_spend_days rename to company_spend_days_off');

    try {
        ModelCallRecords::callFor($a);
        $records = ModelCallRecords::all();
    } finally {
        $owner->statement('alter table company_spend_days_off rename to company_spend_days');
    }

    expect($records)->toHaveCount(0)
        ->and(CompanySpends::queue()->count())->toBe(1);
});

it('výmaz člověka ani retence záznamů agregát nezmění', function () {
    // TODO(#296): až bude výmaz člověka, volat místo mazání níž jeho skutečnou akci.
    $a = Companies::create('Hájek podlahy');
    config(['ai.model' => 'claude-sonnet-5-5']);
    FakeModel::swap([Reply::withText('Dobrý den, pane Nováku', new Usage(inputTokens: 1000))]);
    ModelCallRecords::callFor($a, 'Jsem Jan Novák, Dlouhá 5');
    $before = CompanySpends::of($a)->all();

    // Výmaz: retenční role smaže záznamy volání člověka hned (návrh, tickety: řádek #73).
    $retention = DB::connection(Connections::RETENTION);
    expect($retention->table('model_calls')->delete())->toBe(1);
    $this->artisan('model:prune', ['--model' => [ModelCall::class]])->assertSuccessful();

    expect(CompanySpends::of($a)->all())->toEqual($before)
        ->and(CompanySpends::costOf($a))->toBe(2000)
        // Agregát na člověka nemá čím ukázat: jen firma, den, režim a čísla.
        ->and(Schema::connection(Connections::OWNER)->getColumnListing('company_spend_days'))
        ->toEqualCanonicalizing(['company_id', 'local_date', 'mode', 'cost_microusd', 'estimated_calls', 'unknown_usage_calls', 'recovered_call_ids'])
        // Mazací role výmazu a retence na agregát nesmí, ani omylem.
        ->and(TablePrivileges::for(Roles::RETENTION, 'company_spend_days'))->toBe(['select'])
        ->and(fn () => $retention->table('company_spend_days')->delete())->toThrow(QueryException::class, 'permission denied');
});

it('izolace firem: firma vidí a přičítá jen svou útratu, mazat nesmí, zaniká s firmou', function () {
    [$a, $b] = Companies::two();
    config(['ai.model' => 'claude-sonnet-5-5']);
    FakeModel::swap([Reply::withText('a', new Usage(inputTokens: 1000)), Reply::withText('b', new Usage(inputTokens: 500))]);
    ModelCallRecords::callFor($a);
    ModelCallRecords::callFor($b);
    $sees = fn (Company $company) => CompanyContext::run($company->id, fn () => CompanySpendDay::query()->pluck('cost_microusd')->all());
    $row = ['company_id' => $b->id, 'local_date' => '2026-01-01', 'mode' => 'x', 'cost_microusd' => 1, 'estimated_calls' => 0, 'unknown_usage_calls' => 0];

    expect($sees($a))->toBe([2000])
        ->and($sees($b))->toBe([1000])
        ->and(CompanySpendDay::query()->count())->toBe(0)
        ->and(fn () => CompanyContext::run($a->id, fn () => DB::connection(Connections::LOG)->table('company_spend_days')->insert($row), Connections::LOG))
        ->toThrow(QueryException::class, 'row-level security')
        ->and(CompanyContext::run($a->id, fn () => DB::connection(Connections::LOG)->table('company_spend_days')->where('company_id', $b->id)->update(['cost_microusd' => 0]), Connections::LOG))
        ->toBe(0)
        ->and(fn () => CompanyContext::run($a->id, fn () => DB::table('company_spend_days')->delete()))
        ->toThrow(QueryException::class, 'permission denied')
        ->and(CompanySpends::costOf($b))->toBe(1000);

    // Mazání firmy zatím nemá akci (ADR 0040): jako v ModelCallIsolationTest, přes RLS i bez práva mazat log.
    DB::connection(Connections::OWNER)->table('domain_events')->where('company_id', $a->id)->delete();
    InsideAction::run($a->id, function () use ($a) {
        DB::table('action_invocations')->delete();
        DB::table('companies')->where('id', $a->id)->delete();
    });

    expect(CompanySpends::of($a))->toHaveCount(0)
        ->and(CompanySpends::costOf($b))->toBe(1000);
});
