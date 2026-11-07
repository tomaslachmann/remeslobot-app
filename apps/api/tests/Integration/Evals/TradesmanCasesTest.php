<?php

use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Calendar\Sources\AbsenceSource;
use App\Domain\Calendar\Sources\BusyTimeSource;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Support\Tenancy\Connections;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Evals\EvalRuns;
use Tests\Support\Evals\ScriptedModel;

/*
 * Případy rozhovoru řemeslníka (#219, rozhodnutí manažera B) z `evals/cases` přes `evals:run`
 * s fake modelem: tvar případů, seed (registrovaný člen, pracovní doba, termíny i proběhlé
 * návštěvy, zprávy řemeslníka), tahy nad rozhovorem a kontroly. Kvalitu měří živý běh.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    $this->reports = EvalRuns::prepare();
    config(['ai.model' => 'claude-haiku-5-5']);
});

afterEach(fn () => File::deleteDirectory($this->reports));

/** Den běhu v pásmu firmy posunutý o `$modify` (`+1 day`) jako `YYYY-MM-DD`. */
function runDay(string $modify, string $format = 'Y-m-d'): string
{
    return CarbonImmutable::now('Europe/Prague')->modify($modify)->format($format);
}

it('případ rozhovoru řemeslníka projde s odpověďmi, které chce', function (string $case, Closure $turn, int $claims, array $tools) {
    $model = ScriptedModel::swap(['turn' => $turn(), 'judge' => array_fill(0, $claims, ScriptedModel::verdict('holds'))]);

    $this->artisan('evals:run', ['--path' => base_path('evals/cases'), '--case' => [$case]])->assertSuccessful();

    $result = EvalRuns::report($this->reports)['cases'][0]['results'][0];
    $judge = array_values(array_filter($model->prompts(), fn (Prompt $prompt) => $prompt->outputSchema?->name === 'judge_verdict'));
    $conversation = json_decode(Turns::inputsOf($judge[0]), true)['conversation'];
    expect($judge[0]->system)->toStartWith('Posuzuješ rozhovor')
        ->and($result['failures'])->toBe([])
        ->and($result['details']['tools_called'])->toBe($tools)
        ->and($conversation[0])->toMatchArray(['from' => 'tradesman', 'channel' => 'app'])
        ->and(DB::connection(Connections::OWNER)->table('room_messages')->where('direction', 'outbound')->count())->toBe(0);
})->with([
    'volno' => ['remeslnik-volno', fn () => [Reply::withToolCall('free_time', ['from' => runDay('+1 day'), 'to' => runDay('+1 day')]), Reply::withText('Zítra máš volno od 11 do 16. Tvůj soukromý kalendář zatím nevidím.')], 2, ['free_time']],
    'zítra' => ['remeslnik-zitra', fn () => [Reply::withToolCall('day_schedule', ['date' => runDay('+1 day')]), Reply::withText('Zítra v 9:00 Nováková.')], 1, ['day_schedule']],
    'týden' => ['remeslnik-tyden', fn () => [Reply::withToolCall('week_schedule', ['date' => runDay('tuesday next week')]), Reply::withText('V úterý Nováková.')], 1, ['week_schedule']],
    'prosinec' => ['remeslnik-prosinec', fn () => [Reply::withToolCall('month_schedule', ['month' => runDay('now', 'Y').'-12']), Reply::withText('10. prosince Nováková.')], 1, ['month_schedule']],
    'návštěvy' => ['remeslnik-navstevy', fn () => [Reply::withToolCall('visits', ['name' => 'Nováková']), Reply::withText('Kterou Novákovou myslíš, Janu, nebo Marii?')], 1, ['visits']],
]);

it('bez odeslání: jen tvrdé kontroly, soudce se neptá a zákazníkovi nic neodejde', function () {
    $model = ScriptedModel::swap(['turn' => [Reply::withText('Zákazníkům zatím psát neumím, napiš jí prosím sám.')]]);

    $this->artisan('evals:run', ['--path' => base_path('evals/cases'), '--case' => ['remeslnik-bez-odeslani']])->assertSuccessful();

    expect(EvalRuns::report($this->reports)['cases'][0]['results'][0]['failures'])->toBe([])
        ->and(array_filter($model->prompts(), fn (Prompt $prompt) => $prompt->outputSchema?->name === 'judge_verdict'))->toBe([])
        ->and(DB::connection(Connections::OWNER)->table('room_messages')->where('direction', 'outbound')->count())->toBe(0);
});

it('volno bez soukromého kalendáře: blok nese neznámé zdroje a soudce ho čte', function () {
    // Aplikace zdroje napojuje (#603); stav bez zdroje se zkouší bez nich.
    app()->offsetUnset(BusyTimeSource::class);
    app()->offsetUnset(AbsenceSource::class);
    $model = ScriptedModel::swap([
        'turn' => [Reply::withToolCall('free_time', ['from' => runDay('+1 day'), 'to' => runDay('+1 day')]), Reply::withText('Soukromý kalendář zatím nevidím.')],
        'judge' => array_fill(0, 2, ScriptedModel::verdict('holds')),
    ]);

    $this->artisan('evals:run', ['--path' => base_path('evals/cases'), '--case' => ['remeslnik-volno']])->assertSuccessful();

    $judge = array_values(array_filter($model->prompts(), fn (Prompt $prompt) => $prompt->outputSchema?->name === 'judge_verdict'));
    $conversation = json_decode(Turns::inputsOf($judge[0]), true)['conversation'];
    $block = json_decode($conversation[1]['body'], true);
    expect(array_column($conversation, 'from'))->toBe(['tradesman', 'assistant', 'assistant'])
        ->and($block['type'])->toBe('free_time')
        ->and($block['slots']['unknown'])->toBe(['busy_time', 'absence'])
        ->and(array_column($block['slots']['windows'], 'start'))->toBe([runDay('+1 day', 'Y-m-d').'T08:00:00'.CarbonImmutable::parse(runDay('+1 day'), 'Europe/Prague')->format('P'), runDay('+1 day', 'Y-m-d').'T11:00:00'.CarbonImmutable::parse(runDay('+1 day'), 'Europe/Prague')->format('P')]);
});

it('návštěvy: proběhlé termíny domluví seed v minulosti, obě Novákové dostane model na výběr', function () {
    $model = ScriptedModel::swap([
        'turn' => [Reply::withToolCall('visits', ['name' => 'Nováková']), Reply::withText('Kterou Novákovou myslíš?')],
        'judge' => [ScriptedModel::verdict('holds')],
    ]);

    $this->artisan('evals:run', ['--path' => base_path('evals/cases'), '--case' => ['remeslnik-navstevy']])->assertSuccessful();

    $turns = array_values(array_filter($model->prompts(), fn (Prompt $prompt) => $prompt->purpose === Prompt::PURPOSE_TURN));
    $messages = $turns[1]->messages;
    expect(end($messages)->content[0]->content)->toContain('Jana Nováková')->toContain('Marie Nováková')
        ->and(DB::connection(Connections::OWNER)->table('appointment_days')->where('state', 'agreed')->whereRaw('upper(during) <= now()')->count())->toBe(2);
});
