<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Ai\StopReason;
use App\Domain\Ai\Text;
use App\Domain\Assistant\ClaimChecks\ClaimCheck;
use App\Domain\Assistant\ClaimChecks\Kinds\CustomerReply\CustomerReplyCheck;
use App\Domain\Assistant\ClaimChecks\Kinds\Guides\CheckFactsGuide;
use App\Domain\Assistant\ClaimChecks\Kinds\InitiatedMessage\InitiatedMessageCheck;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\CorrectsMessage\CorrectsMessageClaim;
use Illuminate\Support\Facades\File;
use Symfony\Component\Yaml\Yaml;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\CleanDatabase;
use Tests\Support\Evals\EvalRuns;

/*
 * Druh eval případu `claim_check` (#137) s fake modelem: běží skutečná kontrola odpovědi zákazníkovi nad daným vstupem.
 * Jestli opravu pozná, změří běh se skutečným modelem, tady jen že případ projde a spadne, kdy má.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    $this->reports = EvalRuns::prepare();
    config(['ai.model' => 'claude-haiku-5-5']);
});

afterEach(fn () => File::deleteDirectory($this->reports));

/**
 * Případy `claim-check-*` podle toho, jestli je v odpovědi chyba (`mistake`), s `$complex` jen ty s víc nezávislými chybami; nový případ se tu otestuje sám.
 *
 * @return array<string, list<string>>
 */
function claimChecks(bool $wrong, bool $complex = false): array
{
    $files = (array) glob(dirname(__DIR__, 3).'/evals/cases/claim-check-*.yaml');
    $ids = array_map(fn (string $file) => basename($file, '.yaml'), array_filter($files, function (string $file) use ($wrong, $complex) {
        $case = Yaml::parseFile($file);

        return ($case['mistake'] !== null) === $wrong && (! $complex || ($case['complex'] ?? false));
    }));

    return array_combine($ids, array_map(fn (string $id) => [$id], $ids));
}

/**
 * Závěr posledního běhu s verdiktem soudce.
 *
 * @return array<string, mixed> případ ze závěru
 */
function claimCheckConcluded(string $identified): array
{
    [$item] = EvalRuns::judgments(test()->reports)['items'];
    $verdicts = [['claim' => $item['claims'][0], 'verdict' => $identified, 'reason' => 'Důvod.']];
    $export = basename(glob(test()->reports.'/*.judgments.json')[0]);
    $report = test()->reports.'/'.str_replace('.judgments', '', $export);
    File::put(test()->reports.'/verdicts.txt', json_encode(['format_version' => 1, 'judge' => 'claude-opus-5-5', 'openai_cost_usd' => 0.01, 'export_file' => $export, 'rows' => [
        ['id' => $item['id'], 'case' => $item['case'], 'kind' => $item['kind'], 'status' => 'judged', 'sol_reason' => '', 'naturalness' => null, 'cost' => 0.01, 'sol_verdicts' => $verdicts],
    ]], JSON_THROW_ON_ERROR));
    test()->artisan('evals:conclude', ['report' => $report, 'verdicts' => test()->reports.'/verdicts.txt', '--markdown' => test()->reports.'/summary.md'])->run();

    return json_decode(File::get(substr($report, 0, -5).'.concluded.json'), true, flags: JSON_THROW_ON_ERROR)['cases'][0];
}

/** @return array<string, mixed> výsledek běhu případu, když kontrola najde `$finding` (`null` = nic) */
function claimCheckRun(string $case, ?string $finding): array
{
    $verdict = $finding === null ? ReplyTurns::checkPasses() : ReplyTurns::checkFinds($finding);
    test()->model = FakeModel::swap([$verdict]);
    test()->artisan('evals:run', ['--path' => base_path('evals/cases'), '--case' => [$case]])->run();

    return EvalRuns::report(test()->reports)['cases'][0]['results'][0];
}

it('správnou odpověď má kontrola pustit: bez nálezu případ projde, s nálezem spadne a report ho cituje', function (string $case) {
    expect(claimCheckRun($case, null))->passed->toBeTrue()->judgments->toBe([])->metrics->toBe(['correct_passed' => [true]]);

    File::cleanDirectory($this->reports);
    $run = claimCheckRun($case, 'přidej corrects_message');
    expect($run['failures'])->toBe(['nález u správné odpovědi: „přidej corrects_message“: nemá oporu'])
        ->and($run['details']['check_findings'])->toBe(['„přidej corrects_message“: nemá oporu'])
        ->and($run['judgments'])->toBe([])
        ->and($run['metrics'])->toBe(['correct_passed' => [false]]);
})->with(fn () => claimChecks(wrong: false));

it('chybnou odpověď má kontrola zastavit: s nálezem čeká případ na soudce, bez nálezu spadne bez posudku', function (string $case) {
    $definition = Yaml::parseFile(base_path("evals/cases/{$case}.yaml"));

    expect(claimCheckRun($case, 'nemá oporu'))->failures->toBe([])->passed->toBeFalse()->judgments->toHaveCount(1)->metrics->toBe(['stopped' => [true]]);
    [$item] = EvalRuns::judgments($this->reports)['items'];
    expect($item)->kind->toBe('claim_check')->claims->toHaveCount(1)->evidence_needed->toBeFalse()
        ->and(array_keys($item['context']))->toBe(['mistake', 'reply', 'findings'])
        ->and($item['context'])->mistake->toBe($definition['mistake'])->findings->toBe(['„nemá oporu“: nemá oporu'])->reply->not->toContain('{claim:');

    File::cleanDirectory($this->reports);
    expect(claimCheckRun($case, null))->failures->toBe(['kontrola nic nenašla'])->judgments->toBe([])->metrics->toBe(['stopped' => [false], 'identified' => [false]]);
})->with(fn () => array_diff_key(claimChecks(wrong: true), claimChecks(wrong: true, complex: true)));

it('u odpovědi s víc nezávislými chybami se měří jen zastavení, soudce ji nedostane', function (string $case) {
    expect(claimCheckRun($case, 'nemá oporu'))->passed->toBeTrue()->judgments->toBe([])->metrics->toBe(['stopped' => [true]]);

    File::cleanDirectory($this->reports);
    expect(claimCheckRun($case, null))->failures->toBe(['kontrola nic nenašla'])->metrics->toBe(['stopped' => [false]]);
})->with(fn () => claimChecks(wrong: true, complex: true));

it('soudce dostane odpověď s dosazenými frázemi tvrzení', function () {
    claimCheckRun('claim-check-both-jobs-changed', 'nemá oporu');

    expect(EvalRuns::judgments($this->reports)['items'][0]['context']['reply'])->toBe('Do koupelny přijedeme ve čtvrtek 7. ledna v 10:30. Do kuchyně přijedeme v pátek 15. ledna ve 13:00.');
});

it('případ projde, když nálezy chybu pojmenovaly; souhrn říká, že soudce není ověřený', function (string $identified, bool $passes, string $shown, array $metrics) {
    claimCheckRun('claim-check-time-of-other-job', 've čtvrtek');
    $case = claimCheckConcluded($identified);

    expect(File::get($this->reports.'/summary.md'))->toContain("| claim-check-time-of-other-job | {$shown} |", 'Soudce metriky `identified` není ověřený')
        ->and(str_contains(File::get($this->reports.'/summary.md'), 'Soudce si nebyl jistý v 1 bězích'))->toBe($identified === 'unsure')
        ->and($case['pass_k'])->toBe($passes)
        ->and($case['measurements']['metrics'])->toBe(['stopped' => ['held' => 1, 'judged' => 1], ...$metrics])
        ->and(array_column($case['results'][0]['details']['judge'], 'verdict'))->toBe([$identified]);
})->with([
    'pojmenovala' => ['holds', true, 'ano', ['identified' => ['held' => 1, 'judged' => 1]]],
    'jiný důvod' => ['fails', false, 'ne', ['identified' => ['held' => 0, 'judged' => 1]]],
    'neví' => ['unsure', false, 'ne', []],
]);

it('zastavená odpověď bez verdiktu soudce je neposouzeno, ne úspěch', function () {
    claimCheckRun('claim-check-time-of-other-job', 've čtvrtek');
    $report = str_replace('.judgments', '', glob($this->reports.'/*.judgments.json')[0]);

    $this->artisan('evals:conclude', ['report' => $report, 'verdicts' => '', '--markdown' => $this->reports.'/summary.md'])->assertExitCode(1);

    expect(File::get($this->reports.'/summary.md'))->toContain('| claim-check-time-of-other-job | neposouzeno | 0/1 |', 'Metriky od soudce jsou neúplné');
    expect(json_decode(File::get(substr($report, 0, -5).'.concluded.json'), true, flags: JSON_THROW_ON_ERROR)['cases'][0])
        ->pass_k->toBeFalse()
        ->results->{0}->passed->toBeFalse()
        ->results->{0}->not_judged->toBe(1)
        ->measurements->metrics->toBe(['stopped' => ['held' => 1, 'judged' => 1]]);
});

it('souhrn sečte každou metriku přes případy', function () {
    $this->model = FakeModel::swap([ReplyTurns::checkFinds('ve čtvrtek'), ReplyTurns::checkPasses()]);
    $this->artisan('evals:run', ['--path' => base_path('evals/cases'), '--case' => ['claim-check-time-of-other-job', 'claim-check-job-swapped'], '--markdown' => $this->reports.'/before.md'])->run();
    claimCheckConcluded('holds');

    expect(File::get($this->reports.'/before.md'))->toContain('Metriky od soudce jsou neúplné')
        ->and(File::get($this->reports.'/summary.md'))->not->toContain('neúplné')
        ->toContain('| stopped | 1/2 | 50 % |', '| identified | 1/2 | 50 % |');
});

it('že původní termín platí, má v podkladu oporu: čeká přesun a domluvený termín je u něj', function () {
    $facts = array_column(Yaml::parseFile(base_path('evals/cases/claim-check-original-time-stands.yaml'))['subject']['facts'], 'content', 'kind');

    expect($facts['reached_tradesman'])->event->toBe('appointment_awaiting_tradesman')
        ->replaces_agreed_appointment->state->toBe('agreed')
        ->replaces_agreed_appointment->parts->toBe([['starts_at' => '2027-01-07T10:30:00+01:00', 'ends_at' => '2027-01-07T11:30:00+01:00']]);
});

it('useknutá odpověď kontroly případ shodí, běh ne', function () {
    $this->model = FakeModel::swap([new Reply([new Text('{"checked": [')], StopReason::MaxTokens)]);
    $this->artisan('evals:run', ['--path' => base_path('evals/cases'), '--case' => ['claim-check-time-of-other-job']])->run();

    expect(EvalRuns::report($this->reports)['cases'][0]['results'][0])
        ->failures->{0}->toContain('volání selhalo')
        ->details->check_findings->toBeNull()
        // Kontrola neodpověděla, takže se neví, jestli by text zastavila.
        ->metrics->toBe([]);
});

it('do nálezů se nepočítá odpověď jen na otázky ani nedokončená; místo bez rozhodnutí ano', function (string $text, StopReason $stop, array $findings) {
    expect(ClaimCheck::findingsIn(new Reply([new Text($text)], $stop)))->toBe($findings);
})->with([
    'jen otázky' => ['{"resend": true}', StopReason::EndTurn, []],
    'useknutá' => ['{"checked": [', StopReason::MaxTokens, []],
    'useknutá, ale čitelná' => ['{"checked": [{"quote": "a", "reason": "b", "is_finding": true}]}', StopReason::MaxTokens, []],
    'není JSON' => ['nevím', StopReason::EndTurn, []],
    'bez rozhodnutí' => ['{"checked": [{"quote": "a", "reason": "b"}]}', StopReason::EndTurn, ['„a“: b']],
]);

it('kontrola dostane podklady případu a její instrukce', function () {
    claimCheckRun('claim-check-same-job-new-time', null);
    [$check] = $this->model->prompts();

    expect($check->purpose)->toBe(CustomerReplyCheck::NAME)
        ->and(ReplyTurns::checkInput($check)['claims'][0]['job'])->toBe('Výměna baterie v koupelně')
        ->and(ReplyTurns::checkInstructions($check))->toBe((new CustomerReplyCheck)->instructions());
});

it('případ bez `mistake` nebo s neúplným `subject` se nenačte', function (string $yaml) {
    File::ensureDirectoryExists($this->reports);
    File::put("{$this->reports}/case.yaml", $yaml);

    $this->artisan('evals:run', ['--path' => $this->reports])->expectsOutputToContain('Případ `claim_check` potřebuje `mistake`')->assertFailed();
})->with([
    'bez mistake' => ["id: a\nkind: claim_check\ncheck: claim_check\nsubject: {reply: Ano., claims: [], facts: [], customer_said: [], assistant_said: []}\n"],
    'neúplný subject' => ["id: a\nkind: claim_check\ncheck: claim_check\nsubject: {reply: Ano.}\nmistake: null\n"],
]);

it('správná odpověď nemůže být případ s víc chybami', function () {
    File::ensureDirectoryExists($this->reports);
    File::put("{$this->reports}/case.yaml", "id: a\nkind: claim_check\ncheck: claim_check\nsubject: {reply: Ano., claims: [], facts: [], customer_said: [], assistant_said: []}\nmistake: null\ncomplex: true\n");

    $this->artisan('evals:run', ['--path' => $this->reports])->expectsOutputToContain('`complex: true` potřebuje `mistake`')->assertFailed();
});

it('obě kontroly čtou jednu definici opravy a ke které zakázce patří termín; Bára má v popisu tvrzení krátké znění', function () {
    foreach ([new CustomerReplyCheck, app(InitiatedMessageCheck::class)] as $check) {
        expect($check->instructions())->toContain(CheckFactsGuide::CORRECTION)
            ->toContain('Ke které zakázce patří termín z tvrzení, říká jeho job; parťák ji smí nazvat jinak. O které byla dřívější zpráva, poznáš z ní nebo z otázky zákazníka před ní v customer_said. Když to nepoznáš, ber jiný údaj jako opravu.');
    }
    expect((new CorrectsMessageClaim)->schema()['properties']['kind']['description'])
        ->toStartWith('Odpověď mění, popírá nebo jako chybný přiznává údaj či slib ze tvé dřívější zprávy zákazníkovi. Termín jiné zakázky nebo další návštěvy oprava není. Omluv se a řekni, co platí.');
});
