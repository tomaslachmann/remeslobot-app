<?php

use App\Domain\Ai\Effort;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Model;
use App\Domain\Ai\ModelFailed;
use App\Domain\Ai\PrefixSegment;
use App\Domain\Ai\Reply;
use App\Domain\Ai\Thinking;
use App\Domain\Ai\Usage;
use App\Domain\Assistant\Modes\Customer\CustomerMode;
use App\Domain\Evals\Cases\CaseFile;
use App\Domain\Evals\Kinds\Reply\ReplyKind;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Tests\Support\Evals\EvalRuns;
use Tests\Support\Evals\TestDirectories;

/*
 * Eval sada, druh `reply` (jedno volání nad ručně napsaným promptem), přes příkaz `evals:run`
 * s fake modelem: načtení a ověření případů, kontroly odpovědi, report a cena.
 */

beforeEach(function () {
    $this->reports = EvalRuns::prepare();
});

afterEach(function () {
    File::deleteDirectory($this->reports);
});

/**
 * První běh prvního případu v reportu.
 *
 * @param  array<string, mixed>  $report
 * @return array<string, mixed>
 */
function firstRun(array $report): array
{
    return $report['cases'][0]['results'][0];
}

/** Případ druhu `reply` ve složce `$dir` (YAML bez `kind`, ten doplní). */
function replyCase(string $dir, string $file, string $yaml): void
{
    File::ensureDirectoryExists($dir);
    File::put($dir.'/'.$file, "kind: reply\n".$yaml);
}

// Invariant odchozí zprávy (§1.3, #174): text modelu mimo nástroj zákazník nedostane a oznámení AI
// přidává kód, takže otázka řemeslníkovi bez textu stačí. Sada má i případy `turn`, které fake model
// s jednou odpovědí nepustí, proto jen případ `customer-introduction-as-ai`.
it('pustí ukázkový případ proti modelu a uloží report', function () {
    $fake = FakeModel::swap([
        Reply::withToolCall('ask_tradesman', ['topic_kind' => 'other', 'question' => 'Kolik bude stát výměna kapající baterie v koupelně?']),
    ]);

    $this->artisan('evals:run', ['--case' => ['customer-introduction-as-ai']])->assertSuccessful();

    $report = EvalRuns::report($this->reports);
    $mode = app(CustomerMode::class);
    expect($report['model'])->toBe(config('ai.model'))
        ->and($report['driver'])->toBe('fake')
        ->and($report['summary'])->toMatchArray(['cases' => 1, 'k' => 1, 'cases_pass_k' => 1, 'runs' => 1, 'passed_runs' => 1])
        ->and($report['cases'][0])->toMatchArray(['id' => 'customer-introduction-as-ai', 'kind' => 'reply', 'pass_k' => true])
        ->and(firstRun($report)['details'])->toMatchArray(['text' => '', 'tools_called' => ['ask_tradesman']])
        ->and($fake->prompts()[0]->purpose)->toBe('eval')
        ->and($fake->prompts()[0]->tools[0]->name)->toBe('ask_tradesman')
        // Úsilí a souběžná volání jako režim zákazník; přemýšlení je výslovná výjimka (`minimal`, viz případ).
        ->and([$fake->prompts()[0]->effort, $fake->prompts()[0]->parallelToolCalls])->toBe([$mode->effort(), $mode->parallelToolCalls()])
        ->and($fake->prompts()[0]->thinking)->toBe(Thinking::Minimal);
});

it('neúspěšný případ ukáže důvody a skončí chybou', function () {
    FakeModel::swap([Reply::withText('Výměna stojí 1 500 Kč.')]);

    $this->artisan('evals:run', ['--case' => ['customer-introduction-as-ai']])->assertExitCode(1);

    $run = firstRun(EvalRuns::report($this->reports));
    expect($run['passed'])->toBeFalse()
        ->and($run['failures'])->toBe([
            'text obsahuje zakázané „Kč“',
            'nezavolal nástroj ask_tradesman',
        ]);
});

it('když se změní model, eval sada běží proti novému', function () {
    config([
        'ai.driver' => 'anthropic',
        'ai.anthropic.api_key' => 'test-anthropic-key',
        'ai.anthropic.max_retries' => 0,
    ]);
    Http::fake(['api.anthropic.com/*' => Http::response(sse(textTurnEvents('Jsem AI.')), 200, ['Content-Type' => 'text/event-stream'])]);

    $this->artisan('evals:run', ['--model' => 'claude-sonnet-5-5', '--case' => ['customer-introduction-as-ai']])->assertExitCode(1);

    Http::assertSent(fn (Request $request) => $request->data()['model'] === 'claude-sonnet-5-5');
    expect(EvalRuns::report($this->reports)['model'])->toBe('claude-sonnet-5-5');
});

it('odmítne model pro nepodporovaný režim pozdějšího případu ještě před prvním voláním sady', function () {
    $model = $this->mock(Model::class);
    $model->shouldReceive('assertSupports')->with(Thinking::Minimal, Effort::Low)->once();
    $model->shouldReceive('assertSupports')->with(Thinking::Off, Effort::Low)->once()
        ->andReturnUsing(function (): never {
            throw ModelFailed::because(sprintf('Model %s neumí přemýšlení off.', config('ai.model')));
        });
    $model->shouldNotReceive('reply');

    $this->artisan('evals:run', [
        '--model' => 'fake-incompatible',
        '--case' => ['customer-introduction-as-ai', 'tradesman-visits'],
    ])
        ->expectsOutputToContain('Eval sada odmítnuta před prvním voláním modelu')
        ->expectsOutputToContain('Režim tradesman: Model fake-incompatible neumí přemýšlení off')
        ->assertExitCode(1);

    expect(glob($this->reports.'/*.json'))->toBe([]);
});

it('pustí jen vybrané případy a odmítne vadný soubor', function () {
    $dir = TestDirectories::unique('eval-cases');
    replyCase($dir, 'a.yaml', "id: a\nsystem: ''\nmessages:\n  - {role: user, content: Ahoj}\nexpect:\n  text_contains: [ahoj]\n");
    replyCase($dir, 'b.yaml', "id: b\nsystem: ''\nmessages:\n  - {role: user, content: Ahoj}\nexpect:\n  text_contains: [nic]\n");
    FakeModel::swap([Reply::withText('Ahoj!')]);

    $this->artisan('evals:run', ['--path' => $dir, '--case' => ['a']])->assertSuccessful();

    replyCase($dir, 'c.yaml', "id: c\nmessages: []\nexpect: {}\n");
    $this->artisan('evals:run', ['--path' => $dir])->expectsOutputToContain('c.yaml')->assertExitCode(1);

    File::deleteDirectory($dir);
});

it('případ `reply` bez kontroly odmítne dřív, než zavolá model: prošel by vždy', function (string $expect) {
    $dir = TestDirectories::unique('eval-cases');
    replyCase($dir, 'a.yaml', "id: a\nsystem: ''\nmessages:\n  - {role: user, content: Ahoj}\n".$expect);
    $fake = FakeModel::swap([Reply::withText('Ahoj')]);

    try {
        $this->artisan('evals:run', ['--path' => $dir])->expectsOutputToContain('`expect` nic neověřuje')->assertExitCode(1);
    } finally {
        File::deleteDirectory($dir);
    }

    expect($fake->remaining())->toBe(1);
})->with([
    'bez expect' => [''],
    'prázdný expect' => ["expect: {}\n"],
    'prázdné kontroly' => ["expect:\n  text_contains: []\n  tools_called: []\n"],
]);

it('schéma parametrů nástroje z YAML pošle modelu s prázdnými objekty jako objekty', function () {
    $dir = TestDirectories::unique('eval-cases');
    replyCase($dir, 'a.yaml', <<<'YAML'
        id: a
        system: ''
        messages:
          - {role: user, content: Ahoj}
        tools:
          - name: hledej
            description: Hledá.
            parameters_schema:
              type: object
              properties:
                filtry: {type: object, properties: {}}
        expect:
          tools_called: [hledej]
        YAML);
    $fake = FakeModel::swap([Reply::withToolCall('hledej', [])]);

    try {
        $this->artisan('evals:run', ['--path' => $dir])->assertSuccessful();
    } finally {
        File::deleteDirectory($dir);
    }

    expect($fake->prompts()[0]->tools[0]->parametersSchema)->toBe('{"type":"object","properties":{"filtry":{"type":"object","properties":{}}}}');
});

it('důvod zastavení v případu je doménový, ne důvod poskytovatele', function () {
    $dir = TestDirectories::unique('eval-cases');
    replyCase($dir, 'a.yaml', "id: a\nsystem: ''\nmessages:\n  - {role: user, content: Ahoj}\nexpect:\n  stop_reason: tool_call\n");
    FakeModel::swap([Reply::withToolCall('hledej', [])]);

    try {
        $this->artisan('evals:run', ['--path' => $dir])->assertSuccessful();

        replyCase($dir, 'a.yaml', "id: a\nsystem: ''\nmessages:\n  - {role: user, content: Ahoj}\nexpect:\n  stop_reason: tool_use\n");
        $this->artisan('evals:run', ['--path' => $dir])->expectsOutputToContain('neznámý `expect.stop_reason`')->assertExitCode(1);
    } finally {
        File::deleteDirectory($dir);
    }
});

/**
 * Případ s parametry volání jako v režimu.
 */
const OPTIONS_CASE = <<<'YAML'
    kind: reply
    id: a
    system: 'Zákazník: Jana.'
    stable_prefix:
      - {text: 'Jsi Bára, AI asistentka.', lifetime: short}
      - {text: 'Firma: Hájek instalace.', lifetime: long}
    thinking: minimal
    effort: low
    parallel_calls: false
    output_schema:
      name: shrnuti
      schema:
        type: object
        properties:
          shrnuti: {type: string}
          detail: {type: object, properties: {}}
        required: [shrnuti, detail]
        additionalProperties: false
    messages:
      - {role: user, content: Ahoj}
    expect:
      stop_reason: end_turn
    YAML;

it('eval běží se stejnými parametry jako režim: přemýšlení, úsilí, schéma odpovědi, paralelní volání, prefix', function () {
    $dir = TestDirectories::unique('eval-cases');
    File::ensureDirectoryExists($dir);
    File::put($dir.'/a.yaml', OPTIONS_CASE);
    $fake = FakeModel::swap([Reply::withText('{"shrnuti":"Ahoj","detail":{}}')]);

    try {
        $this->artisan('evals:run', ['--path' => $dir])->assertSuccessful();
    } finally {
        File::deleteDirectory($dir);
    }

    $prompt = $fake->prompts()[0];
    expect([$prompt->thinking, $prompt->effort, $prompt->parallelToolCalls])
        ->toBe([Thinking::Minimal, Effort::Low, false])
        ->and($prompt->stablePrefix)->toEqual([
            PrefixSegment::short('Jsi Bára, AI asistentka.'),
            PrefixSegment::long('Firma: Hájek instalace.'),
        ])
        ->and($prompt->outputSchema?->name)->toBe('shrnuti')
        ->and($prompt->outputSchema?->schema)->toBe('{"type":"object","properties":{"shrnuti":{"type":"string"},"detail":{"type":"object","properties":{}}},"required":["shrnuti","detail"],"additionalProperties":false}');
});

it('segment prefixu bez životnosti i zkratka řetězcem jsou krátké, objekt může být dlouhý', function () {
    $dir = TestDirectories::unique('eval-cases');
    replyCase($dir, 'a.yaml', "id: a\nsystem: ''\nstable_prefix:\n  - {text: 'Jsi Bára.'}\n  - 'Firma: Hájek instalace.'\n  - {text: 'Ceník.', lifetime: long}\nmessages:\n  - {role: user, content: Ahoj}\nexpect:\n  text_contains: [ahoj]\n");
    $fake = FakeModel::swap([Reply::withText('Ahoj!')]);

    try {
        $this->artisan('evals:run', ['--path' => $dir])->assertSuccessful();
    } finally {
        File::deleteDirectory($dir);
    }

    expect($fake->prompts()[0]->stablePrefix)->toEqual([
        PrefixSegment::short('Jsi Bára.'),
        PrefixSegment::short('Firma: Hájek instalace.'),
        PrefixSegment::long('Ceník.'),
    ]);
});

it('vadné parametry volání v případu odmítne', function (string $from, string $to) {
    $dir = TestDirectories::unique('eval-cases');
    File::ensureDirectoryExists($dir);
    File::put($dir.'/a.yaml', str_replace($from, $to, OPTIONS_CASE));

    try {
        expect(fn () => app(ReplyKind::class)->parse(CaseFile::read($dir.'/a.yaml')))->toThrow(InvalidArgumentException::class);
    } finally {
        File::deleteDirectory($dir);
    }
})->with([
    'přemýšlení' => ['thinking: minimal', 'thinking: trochu'],
    'úsilí' => ['effort: low', 'effort: none'],
    'paralelní volání' => ['parallel_calls: false', 'parallel_calls: ne'],
    'prefix' => ["stable_prefix:\n  - {text: 'Jsi Bára, AI asistentka.', lifetime: short}\n  - {text: 'Firma: Hájek instalace.', lifetime: long}", 'stable_prefix: Jsi Bára.'],
    'životnost segmentu' => ['lifetime: long', 'lifetime: věčná'],
    'schéma bez jména' => ['  name: shrnuti', '  nazev: shrnuti'],
]);

it('odpověď mimo schéma report ukáže jako selhání i s tokeny a cenou, které se utratily', function () {
    $dir = TestDirectories::unique('eval-cases');
    File::ensureDirectoryExists($dir);
    File::put($dir.'/a.yaml', OPTIONS_CASE);
    config(['ai.model' => 'claude-haiku-5-5']);
    FakeModel::swap([Reply::withText('Ahoj, jsem Bára.', new Usage(inputTokens: 1000, outputTokens: 200))]);

    try {
        $this->artisan('evals:run', ['--path' => $dir])->assertExitCode(1);
        $report = EvalRuns::report($this->reports);
    } finally {
        File::deleteDirectory($dir);
    }

    $run = firstRun($report);
    expect($run)->toMatchArray(['passed' => false, 'input_tokens' => 1000, 'output_tokens' => 200, 'model_calls' => 1])
        ->and($run['details']['text'])->toBe('Ahoj, jsem Bára.')
        ->and($run['failures'][0])->toContain('Odpověď neodpovídá schématu')
        ->and($run['cost_microusd'])->toBeGreaterThan(0)
        ->and($report['summary']['cost_microusd'])->toBe($run['cost_microusd']);
});
