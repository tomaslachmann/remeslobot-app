<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    $this->reports = storage_path('framework/testing/evals-'.uniqid());
    config(['ai.evals.reports' => $this->reports]);
});

afterEach(function () {
    File::deleteDirectory($this->reports);
});

/**
 * @return array<string, mixed>
 */
function lastReport(string $dir): array
{
    $files = glob($dir.'/*.json') ?: [];
    expect($files)->toHaveCount(1);

    return json_decode((string) file_get_contents($files[0]), true);
}

it('pustí ukázkový případ proti modelu a uloží report', function () {
    $fake = FakeModel::swap([
        Reply::withToolCall('preda_remeslnikovi', ['shrnuti' => 'Výměna baterie'], text: 'Dobrý den, jsem Bára, AI asistentka. Cenu vám řekne pan Hájek.'),
    ]);

    $this->artisan('evals:run')->assertSuccessful();

    $report = lastReport($this->reports);
    expect($report['model'])->toBe(config('ai.model'))
        ->and($report['driver'])->toBe('fake')
        ->and($report['summary'])->toMatchArray(['total' => 1, 'passed' => 1, 'failed' => 0])
        ->and($report['cases'][0]['id'])->toBe('predstaveni-jako-ai')
        ->and($report['cases'][0]['tools_called'])->toBe(['preda_remeslnikovi'])
        ->and($fake->prompts()[0]->purpose)->toBe('eval')
        ->and($fake->prompts()[0]->tools[0]->name)->toBe('preda_remeslnikovi');
});

it('neúspěšný případ ukáže důvody a skončí chybou', function () {
    FakeModel::swap([Reply::withText('Výměna stojí 1 500 Kč.')]);

    $this->artisan('evals:run')->assertFailed();

    $case = lastReport($this->reports)['cases'][0];
    expect($case['passed'])->toBeFalse()
        ->and($case['failures'])->toBe([
            'text obsahuje zakázané „Kč“',
            'text nesplňuje /\bAI\b|umělá inteligence/iu',
            'nezavolal nástroj preda_remeslnikovi',
        ]);
});

it('když se změní model, eval sada běží proti novému', function () {
    config([
        'ai.driver' => 'bedrock',
        'ai.bedrock.api_key' => 'test-bedrock-key',
        'ai.bedrock.max_retries' => 0,
    ]);
    Http::fake(['bedrock-runtime.eu-central-1.amazonaws.com/*' => Http::response(sse(textTurnEvents('Jsem AI.')), 200, ['Content-Type' => 'text/event-stream'])]);

    $this->artisan('evals:run', ['--model' => 'eu.anthropic.claude-sonnet-5-5'])->assertFailed();

    Http::assertSent(fn (Request $request) => $request->data()['model'] === 'eu.anthropic.claude-sonnet-5-5');
    expect(lastReport($this->reports)['model'])->toBe('eu.anthropic.claude-sonnet-5-5');
});

it('pustí jen vybrané případy a odmítne vadný soubor', function () {
    $dir = storage_path('framework/testing/cases-'.uniqid());
    File::ensureDirectoryExists($dir);
    File::put($dir.'/a.yaml', "id: a\nsystem: ''\nmessages:\n  - {role: user, content: Ahoj}\nexpect:\n  text_contains: [ahoj]\n");
    File::put($dir.'/b.yaml', "id: b\nsystem: ''\nmessages:\n  - {role: user, content: Ahoj}\nexpect:\n  text_contains: [nic]\n");
    FakeModel::swap([Reply::withText('Ahoj!')]);

    $this->artisan('evals:run', ['--path' => $dir, '--case' => ['a']])->assertSuccessful();

    File::put($dir.'/c.yaml', "id: c\nmessages: []\nexpect: {}\n");
    $this->artisan('evals:run', ['--path' => $dir])->expectsOutputToContain('c.yaml')->assertFailed();

    File::deleteDirectory($dir);
});

it('schéma parametrů nástroje z YAML pošle modelu s prázdnými objekty jako objekty', function () {
    $dir = storage_path('framework/testing/cases-'.uniqid());
    File::ensureDirectoryExists($dir);
    File::put($dir.'/a.yaml', <<<'YAML'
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
    $dir = storage_path('framework/testing/cases-'.uniqid());
    File::ensureDirectoryExists($dir);
    File::put($dir.'/a.yaml', "id: a\nsystem: ''\nmessages:\n  - {role: user, content: Ahoj}\nexpect:\n  stop_reason: tool_call\n");
    FakeModel::swap([Reply::withToolCall('hledej', [])]);

    try {
        $this->artisan('evals:run', ['--path' => $dir])->assertSuccessful();

        File::put($dir.'/a.yaml', "id: a\nsystem: ''\nmessages:\n  - {role: user, content: Ahoj}\nexpect:\n  stop_reason: tool_use\n");
        $this->artisan('evals:run', ['--path' => $dir])->expectsOutputToContain('neznámý `expect.stop_reason`')->assertFailed();
    } finally {
        File::deleteDirectory($dir);
    }
});
