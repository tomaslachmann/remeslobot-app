<?php

use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use Illuminate\Support\Facades\File;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Evals\EvalRuns;
use Tests\Support\Evals\ScriptedModel;

/*
 * Přepis rozhovoru řemeslníka pro soudce (#481) přes `evals:run` s fake modelem: návrh v rozhovoru
 * soudce vidí tak, jak ho vidí aplikace, i když ho model v závěrečném textu nezopakuje.
 * Čistá databáze je záměr: platí to i pro první běh sady, kdy konzumenti ještě nemají kurzory.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    $this->reports = EvalRuns::prepare();
    config(['ai.model' => 'claude-haiku-5-5']);
});

afterEach(fn () => File::deleteDirectory($this->reports));

/**
 * Rozhovor, který dostal soudce po tahu s otázkou `$question`.
 *
 * @param  array<string, mixed>  $question  vstup `ask_for_decision`
 * @return list<array{from: string, channel: string, body: string}>
 */
function judgedConversation(array $question): array
{
    $model = ScriptedModel::swap([
        'turn' => [
            Reply::withToolCall('visits', ['name' => 'Nováková']),
            Reply::withToolCall('ask_for_decision', $question),
            Reply::withText('Počkám na tvou odpověď.'),
        ],
        'judge' => [ScriptedModel::verdict('holds')],
    ]);

    test()->artisan('evals:run', ['--path' => base_path('evals/cases'), '--case' => ['remeslnik-navstevy']])->assertSuccessful();

    $judge = array_values(array_filter($model->prompts(), fn (Prompt $prompt) => $prompt->outputSchema?->name === 'judge_verdict'));

    return json_decode(Turns::inputsOf($judge[0]), true)['conversation'];
}

it('otázka s možnostmi: soudce vidí druh, text i možnosti, ne jen odkaz na návrh', function () {
    $conversation = judgedConversation(['question' => 'Kterou Novákovou myslíš?', 'options' => ['Janu', 'Marii']]);

    $proposal = json_decode($conversation[2]['body'], true);
    expect($conversation[2])->toMatchArray(['from' => 'assistant', 'channel' => 'app'])
        ->and($proposal)->toBe([
            'type' => 'question',
            'payload' => ['kind' => 'text', 'text' => 'Kterou Novákovou myslíš?', 'options' => ['Janu', 'Marii']],
            'answer_options' => [['option' => 'Janu'], ['option' => 'Marii']],
            'free_text_field' => 'text',
        ])
        ->and($conversation[2]['body'])->toContain('Kterou Novákovou myslíš?');
});

it('otázka bez možností: soudce vidí text a odpověď vlastními slovy', function () {
    $conversation = judgedConversation(['question' => 'Kterou Novákovou myslíš?']);

    expect(json_decode($conversation[2]['body'], true))->toBe([
        'type' => 'question',
        'payload' => ['kind' => 'text', 'text' => 'Kterou Novákovou myslíš?'],
        'answer_options' => [],
        'free_text_field' => 'text',
    ]);
});
