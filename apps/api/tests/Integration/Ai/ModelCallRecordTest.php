<?php

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\CreatesOwner;
use App\Domain\Actions\Risk\Free\Free;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Internal\Recording\ModelCallNotRecorded;
use App\Domain\Ai\Message;
use App\Domain\Ai\Model;
use App\Domain\Ai\ModelFailed;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Ai\Stream\Event;
use App\Domain\Ai\Tool;
use App\Domain\Ai\Usage;
use App\Domain\Company\Company;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Evals\EvalRuns;
use Tests\Support\ModelCallRecords;

/*
 * Záznam volání modelu: co se zapíše a kdy. Zapisuje se vlastním spojením a commituje
 * nezávisle na volajícím (ADR 0035), proto se ověřuje po skutečném commitu, proto Integration.
 * Izolaci firem testuje ModelCallIsolationTest, retenci ModelCallRetentionTest.
 */

uses(CleanDatabase::class);

it('zaznamená každé volání: firmu z actingFor, vstup, výstup, model, latenci, tokeny a cenu', function () {
    $a = Companies::create('Hájek podlahy');
    config(['ai.model' => 'claude-sonnet-5-5', 'ai.calls.retention_days' => 7]);
    FakeModel::swap([Reply::withText('Jsem AI.', new Usage(inputTokens: 1000, outputTokens: 200, cacheReadTokens: 500))]);

    ModelCallRecords::callFor($a, 'Dobrý den');

    $call = ModelCallRecords::all()->sole();

    expect($call->company_id)->toBe($a->id)
        ->and($call->purpose)->toBe('test')
        ->and($call->provider)->toBe('fake')
        ->and($call->model)->toBe('claude-sonnet-5-5')
        ->and($call->status)->toBe('ok')
        ->and($call->stop_reason)->toBe('end_turn')
        ->and(json_decode($call->request, true)['messages'][0]['content'][0]['text'])->toBe('Dobrý den')
        ->and(json_decode($call->response, true)['content'][0]['text'])->toBe('Jsem AI.')
        ->and($call->input_tokens)->toBe(1000)
        ->and($call->output_tokens)->toBe(200)
        ->and($call->cache_read_tokens)->toBe(500)
        // 1000 × 2 + 200 × 10 + 500 × 0,1 = 4050 µUSD
        ->and($call->cost_microusd)->toBe(4050)
        ->and($call->latency_ms)->toBeGreaterThanOrEqual(0)
        ->and($call->first_text_ms)->not->toBeNull()
        ->and($call->retention_days)->toBe(7)
        ->and(ModelCallRecords::retentionSeconds())->toBe(7 * 24 * 3600);
});

it('počítá zápis do krátké a dlouhé cache každý svou cenou (usage z dokumentace)', function () {
    $a = Companies::create('Hájek podlahy');
    config(['ai.model' => 'claude-haiku-5-5']);
    // Usage z dokumentace Anthropicu k hodinové cache: zápis do krátké a dlouhé cache zvlášť.
    FakeModel::swap([Reply::withText('Jsem AI.', new Usage(inputTokens: 2048, outputTokens: 503, cacheReadTokens: 1800, cacheWriteShortTokens: 148, cacheWriteLongTokens: 100))]);

    ModelCallRecords::callFor($a);

    $call = ModelCallRecords::all()->sole();

    expect($call->cache_write_short_tokens)->toBe(148)
        ->and($call->cache_write_long_tokens)->toBe(100)
        // 2048 × 0,1 + 503 × 0,5 + 1800 × 0,01 + 148 × 0,125 + 100 × 0,2 = 513 µUSD
        ->and($call->cost_microusd)->toBe(513);
});

it('cenu Haiku určuje délka celého vstupu včetně tokenů cache', function () {
    $a = Companies::create('Hájek podlahy');
    config(['ai.model' => 'claude-haiku-5-5']);
    FakeModel::swap([
        Reply::withText('ok', new Usage(inputTokens: 1000, outputTokens: 10, cacheReadTokens: 99000)),
        Reply::withText('ok', new Usage(inputTokens: 1000, outputTokens: 10, cacheReadTokens: 99000, cacheWriteLongTokens: 1)),
    ]);
    ModelCallRecords::callFor($a);
    ModelCallRecords::callFor($a);
    $prices = ModelCallRecords::all()->pluck('cost_microusd')->sort()->values()->all();
    expect($prices)->toBe([1095, 5476]);
});

it('volání v actingFor firmy (mimo run) zapíše záznam za firmu a hlavní spojení během něj nedrží transakci', function () {
    $a = Companies::create('Hájek podlahy');
    $duringCall = null;
    FakeModel::swap([function () use (&$duringCall) {
        $duringCall = [
            'main' => DB::connection(Connections::APP)->transactionLevel(),
            'log' => DB::connection(Connections::LOG)->transactionLevel(),
        ];

        return Reply::withText('ok');
    }]);

    ModelCallRecords::callFor($a);

    expect($duringCall)->toBe(['main' => 0, 'log' => 0])
        ->and(ModelCallRecords::all()->sole()->company_id)->toBe($a->id)
        ->and(DB::connection(Connections::LOG)->transactionLevel())->toBe(0);
});

it('eval zaznamená bez firmy, i selhání, a výjimku pošle dál', function () {
    FakeModel::swap([fn () => throw ModelFailed::because('poskytovatel nedostupný')]);

    expect(fn () => ModelCallRecords::callEval())->toThrow(ModelFailed::class, 'poskytovatel nedostupný');

    $call = ModelCallRecords::all()->sole();
    expect($call->company_id)->toBeNull()
        ->and($call->purpose)->toBe(Prompt::PURPOSE_EVAL)
        ->and($call->status)->toBe('failed')
        ->and($call->error)->toBe('poskytovatel nedostupný')
        ->and($call->response)->toBeNull()
        ->and($call->cost_microusd)->toBeNull();
});

it('záznam bez firmy smí být jen eval: aplikace odmítne volat a databáze odmítne zapsat', function () {
    $fake = FakeModel::swap([Reply::withText('ok')]);
    $owner = DB::connection(Connections::OWNER)->table('model_calls');

    expect(fn () => app(Model::class)->reply(ModelCallRecords::prompt()))->toThrow(LogicException::class, 'Bez firmy smí jen eval')
        ->and($fake->prompts())->toBe([])
        // Vlastník obchází RLS, check platí i pro něj.
        ->and(fn () => $owner->insert(ModelCallRecords::row(null)))->toThrow(QueryException::class, 'model_calls_company_or_eval');

    $owner->insert(ModelCallRecords::row(null, ['purpose' => Prompt::PURPOSE_EVAL]));

    expect(ModelCallRecords::all()->pluck('purpose')->all())->toBe([Prompt::PURPOSE_EVAL]);
});

it('model mimo ceník zaznamená bez ceny', function () {
    $a = Companies::create('Hájek podlahy');
    config(['ai.model' => 'nejaky-jiny-model']);
    FakeModel::swap([Reply::withText('Ahoj', new Usage(inputTokens: 10, outputTokens: 5))]);

    ModelCallRecords::callFor($a);

    expect(ModelCallRecords::all()->sole()->cost_microusd)->toBeNull();
});

it('záznam selhání přežije rollback transakce volajícího', function () {
    $a = Companies::create('Hájek podlahy');
    FakeModel::swap([fn () => throw ModelFailed::because('poskytovatel nedostupný')]);

    expect(fn () => CompanyContext::run($a->id, fn () => app(Model::class)->reply(ModelCallRecords::prompt())))->toThrow(ModelFailed::class);

    expect(ModelCallRecords::all()->map(fn (stdClass $record) => [$record->company_id, $record->status])->all())
        ->toBe([[$a->id, 'failed']]);
});

it('zápis záznamu nečeká věčně na zámek volajícího: po lock_timeout se nahlásí a odpověď se vrátí', function () {
    $a = Companies::create('Hájek podlahy');
    Exceptions::fake();
    FakeModel::swap([Reply::withText('ok')]);
    $timeout = 'database.connections.'.Connections::LOG.'.server_options.lock_timeout';
    $default = config($timeout);

    expect($default)->toBe('5s')
        ->and(DB::connection(Connections::LOG)->scalar('show lock_timeout'))->toBe('5s');

    config([$timeout => '200ms']);
    DB::purge(Connections::LOG);

    try {
        // Zamčená firma: cizí klíč záznamu čeká na zámek, který drží tentýž proces.
        $answer = CompanyContext::run($a->id, function () use ($a) {
            Company::query()->lockForUpdate()->findOrFail($a->id);

            return app(Model::class)->reply(ModelCallRecords::prompt())->text();
        });
    } finally {
        config([$timeout => $default]);
        DB::purge(Connections::LOG);
    }

    expect($answer)->toBe('ok')
        ->and(ModelCallRecords::all())->toHaveCount(0);
    Exceptions::assertReported(fn (ModelCallNotRecorded $e) => str_contains($e->getMessage(), '55P03'));
});

it('zápis záznamu v transakci, která firmu zakládá, nečeká: firmu ještě nevidí, hned selže na cizím klíči a nahlásí se', function () {
    Exceptions::fake();
    FakeModel::swap([Reply::withText('ok')]);
    $id = (string) Str::uuid7();
    $createAndCall = new class implements CreatesOwner, Free
    {
        public function handle(ActionContext $context): array
        {
            Company::query()->forceCreate(['id' => $context->companyId(), 'slug' => 'nova-'.Str::lower(Str::random(4)), 'name' => 'Nová firma']);

            return ['answer' => app(Model::class)->reply(ModelCallRecords::prompt())->text()];
        }
    };

    $start = hrtime(true);
    $result = app(Actions::class)->run(Actor::system($id), $createAndCall);
    $seconds = (hrtime(true) - $start) / 1e9;

    // `lock_timeout` logu je 5 s; zápis na něj nečekal.
    expect($result->data)->toBe(['answer' => 'ok'])
        ->and($seconds)->toBeLessThan(2.0)
        ->and(ModelCallRecords::all())->toHaveCount(0);
    Exceptions::assertReported(fn (ModelCallNotRecorded $e) => str_contains($e->getMessage(), '23503'));
});

it('eval report má latenci a cenu ze stejného měření jako záznam volání', function () {
    $reports = EvalRuns::prepare();
    config(['ai.model' => 'claude-haiku-5-5']);
    FakeModel::swap([function () {
        usleep(5_000);

        return Reply::withToolCall('ask_tradesman', ['topic_kind' => 'other', 'question' => 'x'], usage: new Usage(inputTokens: 1000, outputTokens: 100));
    }]);

    try {
        $this->artisan('evals:run', ['--case' => ['customer-introduction-as-ai']])->assertSuccessful();
        $report = EvalRuns::report($reports);
    } finally {
        File::deleteDirectory($reports);
    }

    $record = ModelCallRecords::all()->sole();
    expect($report['cases'][0]['results'][0])->toMatchArray(['latency_ms' => $record->latency_ms, 'cost_microusd' => $record->cost_microusd])
        ->and($record->cost_microusd)->toBe(150);
});

it('odpověď mimo schéma je selhání, ale záznam nese odpověď, tokeny i cenu, protože se utratila', function () {
    $a = Companies::create('Hájek podlahy');
    config(['ai.model' => 'claude-haiku-5-5']);
    FakeModel::swap([Reply::withToolCall('reply_customer', ['text' => 1], usage: new Usage(inputTokens: 1000, outputTokens: 200))]);
    $prompt = new Prompt('', [Message::user('Kolik stojí baterie?')], Prompt::PURPOSE_TURN, tools: [
        new Tool('reply_customer', 'Odpoví zákazníkovi.', '{"type":"object","properties":{"text":{"type":"string"}},"required":["text"],"additionalProperties":false}', strict: true),
    ]);
    $events = [];
    $collect = function (Event $event) use (&$events) {
        $events[] = $event->payload();
    };

    expect(fn () => callModelFor($a, $prompt, $collect))->toThrow(ModelFailed::class, 'Odpověď neodpovídá schématu: vstup nástroje `reply_customer`: /text');

    $call = ModelCallRecords::all()->sole();
    expect($call->status)->toBe('failed')
        ->and($call->error)->toContain('vstup nástroje `reply_customer`')
        ->and($call->stop_reason)->toBe('tool_call')
        ->and(json_decode((string) $call->response, true)['content'][0]['input'])->toBe(['text' => 1])
        ->and([$call->input_tokens, $call->output_tokens])->toBe([1000, 200])
        ->and($call->cost_microusd)->toBeGreaterThan(0)
        ->and(end($events))->toBe(['type' => 'error', 'category' => 'provider', 'message' => 'Model teď neodpověděl.']);
});

it('když kontrola schématu sama selže, je to porušení: útrata i odpověď zůstanou v záznamu', function () {
    $a = Companies::create('Hájek podlahy');
    config(['ai.model' => 'claude-haiku-5-5']);
    Exceptions::fake();
    FakeModel::swap([Reply::withToolCall('reply_customer', ['text' => 'Dobrý den.'], usage: new Usage(inputTokens: 1000, outputTokens: 200))]);
    // Rozbitý `$ref` konstruktor nástroje nepustí (kompiluje schéma); tady se obchází, aby se
    // ověřila pojistka v záznamu pro schéma, které by kompilací přesto proklouzlo.
    $tool = (new ReflectionClass(Tool::class))->newInstanceWithoutConstructor();
    (function () {
        [$this->name, $this->description, $this->strict] = ['reply_customer', 'Odpoví zákazníkovi.', true];
        $this->parametersSchema = '{"type":"object","properties":{"text":{"$ref":"#/$defs/chybi"}},"required":["text"]}';
    })->call($tool);
    $prompt = new Prompt('', [Message::user('Kolik stojí baterie?')], Prompt::PURPOSE_TURN, tools: [$tool]);
    $events = [];
    $collect = function (Event $event) use (&$events) {
        $events[] = $event->payload();
    };

    expect(fn () => callModelFor($a, $prompt, $collect))->toThrow(ModelFailed::class, 'kontrola schématu selhala');

    $call = ModelCallRecords::all()->sole();
    expect($call->status)->toBe('failed')
        ->and(json_decode((string) $call->response, true)['content'][0]['input'])->toBe(['text' => 'Dobrý den.'])
        ->and([$call->input_tokens, $call->output_tokens])->toBe([1000, 200])
        ->and($call->cost_microusd)->toBeGreaterThan(0)
        ->and(end($events))->toBe(['type' => 'error', 'category' => 'provider', 'message' => 'Model teď neodpověděl.']);
    Exceptions::assertReported(InvalidArgumentException::class);
});

it('port zachová útratu strict volání a odliší NUL od doslovného zápisu', function (string $text, bool $rejected) {
    $this->travelTo(CarbonImmutable::parse('2026-11-09 10:00:00', 'Europe/Prague'));
    $company = Companies::create('Hájek podlahy');
    config(['ai.model' => 'claude-haiku-5-5']);
    FakeModel::swap([Reply::withToolCall('reply_customer', ['text' => $text], usage: new Usage(inputTokens: 1000, outputTokens: 200))]);
    $prompt = new Prompt('', [Message::user('Kolik stojí baterie?')], Prompt::PURPOSE_TURN, tools: [
        new Tool('reply_customer', 'Odpoví zákazníkovi.', '{"type":"object","properties":{"text":{"type":"string"}},"required":["text"],"additionalProperties":false}', strict: true),
    ]);

    $reply = callModelFor($company, $prompt);

    expect($reply->callId)->not->toBeNull()
        ->and($reply->toolCalls()[0]->inputRejected)->toBe($rejected)
        ->and($reply->toolCalls()[0]->input)->toBe($rejected ? [] : ['text' => $text])
        ->and(ModelCallRecords::all()->sole()->cost_microusd)->toBe(200);
})->with([
    'NUL' => ["před\0za", true],
    'doslovný zápis' => ['před\u0000za', false],
]);

it('zaznamená cenu odpovědi s argumentem příliš hlubokým pro JSON záznam', function () {
    $company = Companies::create('Hájek podlahy');
    config(['ai.model' => 'claude-haiku-5-5']);
    $input = ['value' => 'list'];
    for ($level = 1; $level < 510; $level++) {
        $input = ['nested' => $input];
    }
    FakeModel::swap([Reply::withToolCall('lookup', $input, usage: new Usage(inputTokens: 1000, outputTokens: 200))]);
    $prompt = new Prompt('', [Message::user('Najdi volný termín.')], Prompt::PURPOSE_TURN, tools: [
        new Tool('lookup', 'Najde volný termín.', '{"type":"object"}'),
    ]);

    expect(fn () => callModelFor($company, $prompt))->toThrow(ModelFailed::class, 'Odpověď modelu nelze zapsat jako JSON');

    $call = ModelCallRecords::all()->sole();
    expect($call->status)->toBe('failed')
        ->and($call->response)->toBeNull()
        ->and([$call->input_tokens, $call->output_tokens, $call->cost_microusd])->toBe([1000, 200, 200]);
});
