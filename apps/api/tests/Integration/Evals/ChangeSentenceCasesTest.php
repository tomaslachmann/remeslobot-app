<?php

use App\Domain\Ai\Reply;
use App\Domain\Evals\Cases\CaseLoader;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Tests\Support\CleanDatabase;
use Tests\Support\Conversation\ChangeSentences;
use Tests\Support\Evals\EvalRuns;
use Tests\Support\Evals\ScriptedModel;

/*
 * Případy věty o změnách (#461) z `evals/cases` přes `evals:run` s fake modelem: Minule po zprávě
 * řemeslníka (`fixtures.seen`), tahy nad rozhovorem a pak věta z tahu, kterou dostane aplikace
 * a posoudí soudce (`outcome.change_sentence`). Kvalitu věty měří živý běh.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    $this->reports = EvalRuns::prepare();
    config(['ai.model' => 'claude-haiku-5-5']);
});

afterEach(fn () => File::deleteDirectory($this->reports));

/** Zítřek běhu v pásmu firmy jako `YYYY-MM-DD`. */
function sentenceRunTomorrow(): string
{
    return CarbonImmutable::now('Europe/Prague')->modify('+1 day')->format('Y-m-d');
}

it('věta nad rozhovorem po Minule: změny jsou odpovědi z tahů, otázka řemeslníka jde zvlášť a soudce dostane větu a data, ze kterých vznikla', function () {
    $model = ScriptedModel::swap([
        'turn' => [Reply::withToolCall('get_day_schedule', ['date' => sentenceRunTomorrow()]), Reply::withToolCall('list_visits', ['name' => 'Horák']), Reply::withText('Zítra v 9:00 Nováková, u Horáka jsi byl před 12 dny.')],
        'sentence' => [ChangeSentences::reply('Od rána: zítra v 9:00 máš Janu Novákovou a u Karla Horáka jsi byl naposledy před 12 dny.')],
    ]);

    $this->artisan('evals:run', ['--path' => base_path('evals/cases'), '--case' => ['change-sentence-names-people']])->assertExitCode(3);

    [$sentence] = ChangeSentences::prompts($model);
    $data = ChangeSentences::data($sentence);
    $item = EvalRuns::judgments($this->reports)['items'][0];
    expect(EvalRuns::report($this->reports)['cases'][0]['results'][0]['failures'])->toBe([])
        // Jeho otázka je před Minule, ale odpovědi na ni jsou ve změnách: model ji dostane zvlášť, v obalu se zdrojem.
        ->and(array_column($data['tradesman_messages'], 'body'))->toBe(['Co mám zítra? A kdy jsem byl naposledy u Horáka?'])
        ->and(array_column($data['tradesman_messages'], 'source'))->toBe(['app'])
        // Změnou ani věcí není: změny a jejich počet jsou jen to, co napsal parťák.
        ->and(array_column($data['changes'], 'author'))->toBe(['assistant', 'assistant', 'assistant'])
        ->and($data['changes_total'])->toBe(3)
        ->and($item['text'])->toBe(['Od rána: zítra v 9:00 máš Janu Novákovou a u Karla Horáka jsi byl naposledy před 12 dny.'])
        // Soudce má táž data jako model věty, i s jeho otázkou, ne kontext tahu.
        ->and(array_diff_key($item['context'], ['now' => 0]))->toBe(array_diff_key($data, ['now' => 0]))
        ->and($item['context']['tradesman_messages'])->toBe($data['tradesman_messages'])
        ->and($item['context'])->not->toHaveKey('conversation');
});

it('když věta z tahu nevznikne, běh neprojde a soudce nedostane co posoudit', function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-06 10:00', 'Europe/Prague'));
    ScriptedModel::swap([
        'turn' => [Reply::withToolCall('list_visits', ['name' => 'Nováková']), Reply::withText('Kterou Novákovou myslíš, Janu, nebo Marii?')],
        'sentence' => [ChangeSentences::reply('')],
    ]);

    $this->artisan('evals:run', ['--path' => base_path('evals/cases'), '--case' => ['change-sentence-waiting-answer']])->assertExitCode(1);

    $export = EvalRuns::judgments($this->reports);
    expect($export['runs'][0]['status'])->toBe('incomplete')
        ->and($export['items'][0])->toMatchArray(['kind' => 'change_sentence', 'status' => 'not_generated', 'text' => []])
        ->and($export['items'][0]['claims'])->not->toBeEmpty();

    expect(EvalRuns::report($this->reports)['cases'][0]['results'][0]['failures'])->toBe(['věta o změnách z tahu nevznikla, aplikace by dostala větu z kódu'])
        ->and(EvalRuns::report($this->reports)['cases'][0]['results'][0]['judgments'])->toBe([]);
});

it('při hodně změnách soudce posuzuje krátkou větu; odstavec místo věty běh neprojde', function (string $sentence, array $failures) {
    ScriptedModel::swap([
        'turn' => [Reply::withText('Zítra máš tři schůzky, u Horáka, Dvořákové a Malého jsi byl minulý týden.')],
        'sentence' => [ChangeSentences::reply($sentence)],
    ]);

    $this->artisan('evals:run', ['--path' => base_path('evals/cases'), '--case' => ['change-sentence-many-changes']]);

    expect(EvalRuns::report($this->reports)['cases'][0]['results'][0]['failures'])->toBe($failures);
})->with([
    'krátká věta' => ['Mezitím: zítra v 9:00 Nováková a pár dalších věcí.', []],
    'odstavec' => [str_repeat('Horák, Dvořáková i Malý. ', 20), ['věta o změnách z tahu nevznikla, aplikace by dostala větu z kódu']],
]);

it('případ srovnání bez nápovědy ve změnách: rod řemeslnice je v datech věty i v datech soudce', function () {
    config(['ai.evals.change_sentence_variants' => [['name' => 'a', 'model' => 'claude-haiku-5-5', 'thinking' => 'off', 'effort' => 'low']]]);
    $model = ScriptedModel::swap(['sentence' => [ChangeSentences::reply('Od včerejška máš u Horáka návštěvu.')]]);

    $this->artisan('evals:run', ['--path' => base_path('evals/cases'), '--case' => ['change-sentence-comparison-gender-woman-no-hint']]);

    $data = ChangeSentences::data(ChangeSentences::prompts($model)[0]);
    expect($data['tradesman_name'])->toBe('Petra Hájková')
        ->and($data['tradesman_gender'])->toBe('female')
        ->and(EvalRuns::judgments($this->reports)['items'][0]['context']['tradesman_gender'])->toBe('female');
});

it('rod u `fixtures.member` je jen female nebo male', function () {
    $path = sys_get_temp_dir().'/veta-'.Str::random(8);
    File::ensureDirectoryExists($path);
    File::put("{$path}/pripad.yaml", "id: a\nkind: turn\ndescription: x\nmode: tradesman\nfixtures:\n  member: {name: Petr, gender: other}\n  tradesman_messages: [Ahoj]\n  seen: true\noutcome:\n  change_sentence: [Věta něco řekne.]\n");

    expect(fn () => app(CaseLoader::class)->load($path))->toThrow(InvalidArgumentException::class, 'female nebo male');

    File::deleteDirectory($path);
});

it('případ s `fixtures.seen` jiným než true ani `outcome.change_sentence` bez tvrzení se nenačte', function (string $yaml) {
    $path = sys_get_temp_dir().'/veta-'.Str::random(8);
    File::ensureDirectoryExists($path);
    File::put("{$path}/pripad.yaml", $yaml);

    expect(fn () => app(CaseLoader::class)->load($path))->toThrow(InvalidArgumentException::class);

    File::deleteDirectory($path);
})->with([
    'seen: false' => ["id: a\nkind: turn\ndescription: x\nmode: tradesman\nfixtures:\n  member: {name: Petr}\n  tradesman_messages: [Ahoj]\n  seen: false\noutcome:\n  change_sentence: [Věta něco řekne.]\n"],
    'bez tvrzení' => ["id: a\nkind: turn\ndescription: x\nmode: tradesman\nfixtures:\n  member: {name: Petr}\n  tradesman_messages: [Ahoj]\n  seen: true\noutcome:\n  change_sentence: []\n"],
]);
