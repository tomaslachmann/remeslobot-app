<?php

use App\Domain\Ai\Message;
use App\Domain\Ai\Prompt;
use App\Domain\Assistant\Modes\Tradesman\Changes\ChangeSentenceModel;
use App\Domain\Assistant\Modes\UnsupportedModeSettings;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\ModelCallRecords;

/*
 * Výchozí model věty o změnách je ID Anthropicu: s jiným ovladačem by každá věta selhala a řemeslník
 * by tiše dostal větu z kódu. Konfigurace se čte znovu, protože záleží na `AI_DRIVER` při načtení.
 */

uses(CleanDatabase::class);

/**
 * Nastavení věty z `config/ai.php` načteného s ovladačem `$driver` a bez `AI_CHANGE_SENTENCE_MODEL`.
 *
 * @return array<string, mixed>
 */
function changeSentenceSettingsFor(string $driver): array
{
    $saved = array_intersect_key($_SERVER, array_flip(['AI_DRIVER', 'AI_CHANGE_SENTENCE_MODEL']));
    $_SERVER['AI_DRIVER'] = $driver;
    $_SERVER['AI_CHANGE_SENTENCE_MODEL'] = '';

    try {
        return (require config_path('ai.php'))['change_sentence'];
    } finally {
        unset($_SERVER['AI_DRIVER'], $_SERVER['AI_CHANGE_SENTENCE_MODEL']);
        $_SERVER += $saved;
    }
}

it('výchozí model věty je rozhodnutí zakladatele: s Anthropicem Sonnet, adaptive, low', function () {
    expect(changeSentenceSettingsFor('anthropic'))->toMatchArray(['model' => 'claude-sonnet-5-5', 'thinking' => 'adaptive', 'effort' => 'low']);
});

it('ovladač bez výchozího modelu věty nedostane ID Anthropicu', function (string $driver) {
    expect(changeSentenceSettingsFor($driver)['model'])->toBeNull();
})->with(['mistral', 'azure', 'fake']);

it('s Mistralem jde v požadavku věty `ai.model` a start aplikace to pustí', function () {
    config([
        'ai.driver' => 'mistral',
        'ai.model' => 'mistral-small-2603',
        'ai.mistral.api_key' => 'test-key',
        'ai.mistral.max_retries' => 0,
        'ai.change_sentence' => changeSentenceSettingsFor('mistral'),
    ]);
    $stream = 'data: '.json_encode(['choices' => [['index' => 0, 'delta' => ['content' => 'Ahoj'], 'finish_reason' => 'stop']], 'usage' => ['prompt_tokens' => 20, 'completion_tokens' => 5]], JSON_THROW_ON_ERROR)."\n\ndata: [DONE]\n\n";
    Http::fake(['https://api.eu.mistral.ai/v1/chat/completions' => Http::response($stream, 200, ['Content-Type' => 'text/event-stream'])]);
    $sentence = app(ChangeSentenceModel::class);
    $prompt = new Prompt('Systém', [Message::user('Ahoj')], Prompt::PURPOSE_EVAL, effort: $sentence->effort(), thinking: $sentence->thinking());

    expect(fn () => $sentence->assertSupported())->not->toThrow(UnsupportedModeSettings::class);
    CompanyContext::actingFor(Companies::create('Bára instalace')->id, fn () => $sentence->port()->reply($prompt));

    Http::assertSent(fn (Request $request) => $request->data()['model'] === 'mistral-small-2603');
    expect(ModelCallRecords::all()->sole()->model)->toBe('mistral-small-2603')
        ->and($sentence->id())->toBe('mistral-small-2603');
});
