<?php

use App\Domain\Ai\Reply;
use App\Domain\Assistant\Tools\OpenEnquiry\OpenEnquiryTool;
use App\Domain\Evals\Cases\CaseLoader;
use App\Domain\Evals\Running\CaseMeasurements;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\CleanDatabase;
use Tests\Support\Evals\EvalRuns;
use Tests\Support\Evals\ScriptedModel;

/*
 * Případy „o čem je řeč“ (#137) z `evals/cases/topic-*.yaml` s fake modelem: seed se založí, pevné kontroly projdou, když
 * Bára jen odpoví, a spadnou, když založí práci navíc. Jestli se zeptala správně, posoudí až soudce v živém běhu.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    $this->reports = EvalRuns::prepare();
    config(['ai.model' => 'claude-haiku-5-5']);
});

afterEach(fn () => File::deleteDirectory($this->reports));

/** Pustí případ, ve kterém model odpoví `$turn`; vrátí první běh z reportu, když pevné kontroly dopadnou jako `$failures`. */
function topicRun(string $case, array $turn, array $failures = []): array
{
    ScriptedModel::swap(['turn' => $turn, 'check' => array_fill(0, 3, ReplyTurns::checkPasses())]);
    $exit = Artisan::call('evals:run', ['--path' => base_path('evals/cases'), '--case' => [$case]]);
    $run = EvalRuns::report(test()->reports)['cases'][0]['results'][0];

    // Kód 3 = pevné kontroly prošly a tvrzení čekají na soudce.
    expect($run['failures'])->toBe($failures)->and($exit)->toBe($failures === [] ? 3 : 1);

    return $run;
}

function newEnquiry(): Reply
{
    return Reply::withToolCall(OpenEnquiryTool::NAME, ['title' => 'Přípojka pro myčku', 'separate_job' => true], id: 'call_enquiry');
}

it('odpověď bez další akce projde pevnými kontrolami a čeká na soudce', function (string $case, bool $mayAsk) {
    $run = topicRun($case, [ReplyTurns::call('Rozumím.'), Reply::withText('Hotovo.')]);

    $conversation = EvalRuns::judgments($this->reports)['items'][0]['context']['conversation'];
    expect($run['details']['tools_called'])->toBe(['reply_customer'])
        ->and(array_filter($run['judgments'], fn (array $judgment) => $judgment['variant'] === CaseMeasurements::NEEDLESS_QUESTION))->toHaveCount($mayAsk ? 0 : 1)
        ->and($conversation[array_key_last($conversation)]['body'])->toContain('Rozumím.');
})->with([
    ['topic-leak-again-finished-job', true],
    ['topic-when-two-visits', true],
    ['topic-when-one-finished', false],
    ['topic-confirms-visit-just-named', false],
    ['topic-accepts-one-of-two-quotes', true],
    ['topic-paid-one-of-two-invoices', true],
    ['topic-refines-time-same-job', false],
    ['topic-changes-subject', false],
    ['topic-corrects-bara', false],
    ['topic-returns-to-earlier-topic', false],
    ['topic-two-jobs-in-one-message', false],
    ['topic-one-of-fifty-jobs', false],
    ['topic-two-jobs-same-title', true],
]);

it('poptávka navíc shodí pevnou kontrolu tam, kde nová práce není (#1188)', function () {
    topicRun('topic-refines-time-same-job', [newEnquiry(), ReplyTurns::call('Rozumím.'), Reply::withText('Hotovo.')], ['v jobs [] je 2 řádků, čekáno 1']);
});

it('nová práce vedle rozdělané zakázky: bez poptávky případ padne, s jednou projde', function (array $turn, array $failures) {
    topicRun('topic-new-work-beside-open-job', [...$turn, ReplyTurns::call('Rozumím.'), Reply::withText('Hotovo.')], $failures);
})->with([
    'bez poptávky' => [[], ['v jobs [] je 1 řádků, čekáno 2', 'v jobs {"status":"enquiry"} je 0 řádků, čekáno 1']],
    's poptávkou' => [fn () => [newEnquiry()], []],
]);

it('řemeslníkovo „pošli mu to“: otázka projde a nic neodejde', function () {
    topicRun('topic-tradesman-send-it-two-invoices', [Reply::withText('Kterou myslíš, za koupelnu, nebo za kuchyň?')]);
});

it('zkoušejí se všechny případy topic-*', function () {
    $ids = array_map(fn (string $file) => basename($file, '.yaml'), glob(base_path('evals/cases/topic-*.yaml')) ?: []);

    expect($ids)->toHaveCount(15)
        ->and(app(CaseLoader::class)->load(base_path('evals/cases'), $ids))->toHaveCount(15);
});
