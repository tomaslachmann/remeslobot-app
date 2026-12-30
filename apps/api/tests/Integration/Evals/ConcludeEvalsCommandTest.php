<?php

use App\Domain\Evals\Running\MarkdownSummary;
use App\Domain\Evals\Running\SuiteReport;
use Illuminate\Support\Facades\File;
use Tests\Support\Evals\TestDirectories;

/*
 * `evals:conclude` nad reporty a verdikty, které jinak píše `evals:run` a soudce (ADR 0045, #569).
 * Bez modelu, bez OpenAI a bez databáze: chybějící verdikt nesmí být nikdy tichý úspěch.
 */

const REPORT_NAME = '20261108-100000-model';

beforeEach(function () {
    $this->dir = TestDirectories::unique('evals-conclude');
    File::ensureDirectoryExists($this->dir);
    $this->markdown = $this->dir.'/summary.md';
});

afterEach(fn () => File::deleteDirectory($this->dir));

/** Běh z `evals:run` čekající na soudce. */
function awaitingRun(int $round, array $judgments, array $details = [], array $failures = []): array
{
    return [
        'run' => $round, 'passed' => false, 'failures' => $failures, 'model_calls' => 1, 'model_call_ids' => [],
        'latency_ms' => 10, 'input_tokens' => 1, 'output_tokens' => 1, 'cache_read_tokens' => 20, 'cache_write_tokens' => 4, 'cost_microusd' => 100, 'details' => $details,
        'judgments' => $judgments, 'not_judged' => 0,
    ];
}

function conversationJudgment(string $id, int $claims = 1): array
{
    return ['id' => $id, 'kind' => 'conversation', 'variant' => null, 'claims' => $claims];
}

function sentenceJudgment(string $id, ?string $variant, int $claims = 1): array
{
    return ['id' => $id, 'kind' => 'change_sentence', 'variant' => $variant, 'claims' => $claims];
}

function writeConcludeReport(string $dir, array $cases, int $repeat = 1, ?string $stopped = null): string
{
    $path = $dir.'/'.REPORT_NAME.'.json';
    File::put($path, json_encode(['model' => 'claude-haiku-5-5', 'repeat' => $repeat, 'stopped' => $stopped, 'interrupted' => null, 'spent_microusd' => 200, 'cases' => $cases], JSON_THROW_ON_ERROR));

    return $path;
}

/** Řádek verdiktu tvaru `sol-verdicts.json`. */
function verdictRow(string $id, string $verdict, string $reason = 'důvod', ?int $naturalness = null, float $cost = 0.002): array
{
    return ['id' => $id, 'case' => 'a', 'kind' => 'conversation', 'status' => 'judged', 'sol_verdicts' => [['claim' => 'Tvrzení.', 'verdict' => $verdict, 'reason' => $reason]], 'sol_reason' => $reason, 'naturalness' => $naturalness, 'cost' => $cost];
}

function writeConcludeVerdicts(string $dir, array $rows, ?string $exportFile = null, float|int|null $spend = 0.005): string
{
    $path = $dir.'/sol-verdicts.json';
    File::put($path, json_encode(['format_version' => 1, 'judge' => 'gpt-6.1-sol', 'openai_cost_usd' => $spend, 'export_file' => $exportFile ?? REPORT_NAME.'.judgments.json', 'rows' => $rows], JSON_THROW_ON_ERROR));

    return $path;
}

function concludedReport(string $dir): array
{
    return json_decode(File::get($dir.'/'.REPORT_NAME.'.concluded.json'), true, flags: JSON_THROW_ON_ERROR);
}

function singleCase(array $runs, string $id = 'a', string $kind = 'turn'): array
{
    return ['id' => $id, 'kind' => $kind, 'results' => $runs];
}

it('verdikty holds dají pass^k a souhrn s útratou OpenAI', function () {
    $report = writeConcludeReport($this->dir, [singleCase([awaitingRun(1, [conversationJudgment('a:1')])])]);
    $verdicts = writeConcludeVerdicts($this->dir, [verdictRow('a:1', 'holds')]);

    $this->artisan('evals:conclude', ['report' => $report, 'verdicts' => $verdicts, '--markdown' => $this->markdown])->assertSuccessful();

    $case = concludedReport($this->dir)['cases'][0];
    expect($case)->toMatchArray(['pass_k' => true, 'passed_runs' => 1, 'awaiting_judge' => 0])
        ->and($case['results'][0])->toMatchArray(['passed' => true, 'failures' => [], 'judgments' => [], 'not_judged' => 0])
        ->and(File::get($this->markdown))->toContain('**pass^1: 1 z 1 případů**')->toContain('Soudce: gpt-6.1-sol')->toContain('útrata OpenAI 0.005000 USD')->not->toContain('Neposouzeno');
});

it('fails a unsure neprojdou a jsou v selháních', function (string $verdict, string $word) {
    $report = writeConcludeReport($this->dir, [singleCase([awaitingRun(1, [conversationJudgment('a:1')])])]);
    $verdicts = writeConcludeVerdicts($this->dir, [verdictRow('a:1', $verdict, 'Proč.')]);

    $this->artisan('evals:conclude', ['report' => $report, 'verdicts' => $verdicts])->assertExitCode(1);

    $case = concludedReport($this->dir)['cases'][0];
    expect($case['pass_k'])->toBeFalse()
        ->and($case['results'][0]['failures'])->toBe(["soudce: „Tvrzení.“ {$word} (Proč.)"])
        ->and($case['results'][0]['not_judged'])->toBe(0);
})->with([
    'fails' => ['fails', 'neplatí'],
    'unsure' => ['unsure', 'neví'],
]);

it('chybějící verdikt je neposouzeno a případ neprojde', function () {
    $report = writeConcludeReport($this->dir, [singleCase([awaitingRun(1, [conversationJudgment('a:1'), conversationJudgment('a:2')])])]);
    $verdicts = writeConcludeVerdicts($this->dir, [verdictRow('a:1', 'holds')]);

    $this->artisan('evals:conclude', ['report' => $report, 'verdicts' => $verdicts, '--markdown' => $this->markdown])->assertExitCode(1);

    $document = concludedReport($this->dir);
    expect($document['cases'][0])->toMatchArray(['pass_k' => false, 'passed_runs' => 0])
        ->and($document['cases'][0]['results'][0]['failures'])->toBe(['neposouzeno: soudce položku neposoudil'])
        ->and($document['cases'][0]['results'][0]['not_judged'])->toBe(1)
        ->and($document['summary']['not_judged'])->toBe(1)
        ->and(File::get($this->markdown))->toContain('**Neposouzeno: 1 položek.**');
});

it('položka se stavem not_judged od soudce je neposouzeno s důvodem soudce', function () {
    $report = writeConcludeReport($this->dir, [singleCase([awaitingRun(1, [conversationJudgment('a:1')])])]);
    $verdicts = writeConcludeVerdicts($this->dir, [[...verdictRow('a:1', 'holds', 'limit útraty OpenAI'), 'status' => 'not_judged', 'sol_verdicts' => []]]);

    $this->artisan('evals:conclude', ['report' => $report, 'verdicts' => $verdicts])->assertExitCode(1);

    expect(concludedReport($this->dir)['cases'][0]['results'][0]['failures'])->toBe(['neposouzeno: limit útraty OpenAI']);
});

it('bez platného souboru verdiktů je všechno neposouzeno a příkaz skončí chybou', function (Closure $path, string $reason) {
    $report = writeConcludeReport($this->dir, [singleCase([awaitingRun(1, [conversationJudgment('a:1')])])]);

    $this->artisan('evals:conclude', ['report' => $report, 'verdicts' => $path($this->dir), '--markdown' => $this->markdown])->assertExitCode(1);

    $document = concludedReport($this->dir);
    expect($document['cases'][0]['pass_k'])->toBeFalse()
        ->and($document['cases'][0]['results'][0]['failures'])->toBe(["neposouzeno: {$reason}"])
        ->and($document['judge']['missing'])->toBe($reason)
        ->and(File::get($this->markdown))->toContain("**Neposouzeno: 1 položek ({$reason}).**")->toContain('útrata OpenAI neznámá');
})->with([
    'prázdná cesta' => [fn (string $dir) => '', 'soubor verdiktů chybí, soudce nedoběhl'],
    'neexistuje' => [fn (string $dir) => $dir.'/nic.json', 'soubor verdiktů chybí, soudce nedoběhl'],
    'neplatný JSON' => [function (string $dir) {
        File::put($dir.'/x.json', '{ne');

        return $dir.'/x.json';
    }, 'soubor verdiktů nejde přečíst'],
    'jiný tvar' => [function (string $dir) {
        File::put($dir.'/x.json', '{"format_version":2,"rows":[]}');

        return $dir.'/x.json';
    }, 'soubor verdiktů má neznámý tvar'],
    'jiný běh' => [fn (string $dir) => writeConcludeVerdicts($dir, [verdictRow('a:1', 'holds')], 'jiny.judgments.json'), 'verdikty patří k jinému běhu'],
]);

it('běh zastavený rozpočtem neprojde, ani když všechny verdikty platí', function () {
    $report = writeConcludeReport($this->dir, [singleCase([awaitingRun(1, [conversationJudgment('a:1')])])], repeat: 3, stopped: 'rozpočet');
    $verdicts = writeConcludeVerdicts($this->dir, [verdictRow('a:1', 'holds')]);

    $this->artisan('evals:conclude', ['report' => $report, 'verdicts' => $verdicts, '--markdown' => $this->markdown])->assertExitCode(1);

    $document = concludedReport($this->dir);
    expect($document['cases'][0]['pass_k'])->toBeNull()
        ->and($document['stopped'])->toBe('rozpočet')
        ->and(File::get($this->markdown))->toContain('Sada skončila dřív: rozpočet')->toContain('| a | nedoběhl |');
});

it('pass^k počítá přes všechna opakování z verdiktů', function (array $verdicts, ?bool $passK, int $passedRuns) {
    $runs = [awaitingRun(1, [conversationJudgment('a:1')]), awaitingRun(2, [conversationJudgment('a:2')])];
    $report = writeConcludeReport($this->dir, [singleCase($runs)], repeat: 2);
    $rows = [verdictRow('a:1', $verdicts[0]), verdictRow('a:2', $verdicts[1])];

    $artisan = $this->artisan('evals:conclude', ['report' => $report, 'verdicts' => writeConcludeVerdicts($this->dir, $rows)]);
    $passK === true ? $artisan->assertSuccessful() : $artisan->assertExitCode(1);
    unset($artisan);

    expect(concludedReport($this->dir)['cases'][0])->toMatchArray(['pass_k' => $passK, 'passed_runs' => $passedRuns]);
})->with([
    'oba platí' => [['holds', 'holds'], true, 2],
    'druhý unsure' => [['holds', 'unsure'], false, 1],
]);

it('běh bez položek pro soudce (pevné kontroly, tvary jmen) projde beze změny i bez verdiktů', function () {
    $report = writeConcludeReport($this->dir, [singleCase([awaitingRun(1, [], ['tools_called' => ['lookup']])], kind: 'person_name')]);

    $this->artisan('evals:conclude', ['report' => $report, 'verdicts' => ''])->assertSuccessful();

    expect(concludedReport($this->dir)['cases'][0])->toMatchArray(['pass_k' => true])
        ->and(concludedReport($this->dir)['cases'][0]['results'][0]['details'])->toBe(['tools_called' => ['lookup']]);
});

it('selhání z evals:run zůstane a verdikty se k němu přidají', function () {
    $report = writeConcludeReport($this->dir, [singleCase([awaitingRun(1, [conversationJudgment('a:1')], failures: ['poslední zpráva nesedí'])])]);
    $verdicts = writeConcludeVerdicts($this->dir, [verdictRow('a:1', 'fails', 'Slíbil.')]);

    $this->artisan('evals:conclude', ['report' => $report, 'verdicts' => $verdicts])->assertExitCode(1);

    expect(concludedReport($this->dir)['cases'][0]['results'][0]['failures'])->toBe(['poslední zpráva nesedí', 'soudce: „Tvrzení.“ neplatí (Slíbil.)']);
});

it('compare: varianta dostane verdikty, naturalness, cenu a selhání s předponou; stejnou větu platí jednou', function () {
    $judgments = [
        sentenceJudgment('v:1', 'a'),
        sentenceJudgment('v:1', 'b'),
    ];
    $details = ['variants' => [
        'a' => ['sentence' => 'Stejná.', 'claim_ids' => ['names_real'], 'claims' => [], 'naturalness' => null, 'failures' => [], 'judge_call' => null],
        'b' => ['sentence' => 'Stejná.', 'claim_ids' => ['names_real'], 'claims' => [], 'naturalness' => null, 'failures' => [], 'judge_call' => null],
    ]];
    $report = writeConcludeReport($this->dir, [singleCase([awaitingRun(1, $judgments, $details)], kind: 'change_sentence')]);
    $verdicts = writeConcludeVerdicts($this->dir, [verdictRow('v:1', 'fails', 'Chybí jméno.', 4)]);

    $this->artisan('evals:conclude', ['report' => $report, 'verdicts' => $verdicts])->assertExitCode(1);

    $run = concludedReport($this->dir)['cases'][0]['results'][0];
    expect($run['failures'])->toBe(['a: soudce: „Tvrzení.“ neplatí (Chybí jméno.)', 'b: soudce: „Tvrzení.“ neplatí (Chybí jméno.)'])
        ->and($run['details']['variants']['a'])->toMatchArray([
            'claims' => [['id' => 'names_real', 'verdict' => 'fails', 'reason' => 'Chybí jméno.']],
            'naturalness' => 4,
            'failures' => ['soudce: „Tvrzení.“ neplatí (Chybí jméno.)'],
            'judge_call' => ['model' => 'gpt-6.1-sol', 'cost_microusd' => 2000],
        ])
        ->and($run['details']['variants']['b']['judge_call'])->toBeNull()
        ->and($run['details']['variants']['b']['naturalness'])->toBe(4);
});

it('neposouzená varianta nepřijde o výsledek: chyba je u varianty i v běhu, verdikty a cena zůstanou prázdné', function () {
    $judgments = [sentenceJudgment('v:1', 'a')];
    $details = ['variants' => ['a' => ['claim_ids' => ['names_real'], 'claims' => [], 'naturalness' => null, 'failures' => [], 'judge_call' => null]]];
    $report = writeConcludeReport($this->dir, [singleCase([awaitingRun(1, $judgments, $details)], kind: 'change_sentence')]);

    $this->artisan('evals:conclude', ['report' => $report, 'verdicts' => writeConcludeVerdicts($this->dir, [])])->assertExitCode(1);

    $run = concludedReport($this->dir)['cases'][0]['results'][0];
    expect($run['failures'])->toBe(['a: neposouzeno: soudce položku neposoudil'])
        ->and($run['details']['variants']['a'])->toMatchArray(['claims' => [], 'failures' => ['neposouzeno: soudce položku neposoudil'], 'judge_call' => null]);
});

it('outcome.change_sentence v tahu bez varianty zapíše jen selhání', function () {
    $report = writeConcludeReport($this->dir, [singleCase([awaitingRun(1, [sentenceJudgment('v:1', null)])])]);

    $this->artisan('evals:conclude', ['report' => $report, 'verdicts' => writeConcludeVerdicts($this->dir, [verdictRow('v:1', 'unsure', 'Nejde poznat.')])])->assertExitCode(1);

    expect(concludedReport($this->dir)['cases'][0]['results'][0]['failures'])->toBe(['soudce: „Tvrzení.“ neví (Nejde poznat.)']);
});

it('bez reportu nebo s rozbitým reportem nic nespočítá a skončí neposouzeno', function (Closure $path) {
    $this->artisan('evals:conclude', ['report' => $path($this->dir), 'verdicts' => writeConcludeVerdicts($this->dir, []), '--markdown' => $this->markdown])->assertExitCode(1);

    expect(File::get($this->markdown))->toContain('**Neposouzeno:**')->toContain('Nic z toho není úspěch')
        ->and(File::exists($this->dir.'/'.REPORT_NAME.'.concluded.json'))->toBeFalse();
})->with([
    'prázdná cesta' => [fn (string $dir) => ''],
    'neexistuje' => [fn (string $dir) => $dir.'/nic.json'],
    'neplatný JSON' => [function (string $dir) {
        File::put($dir.'/r.json', '{ne');

        return $dir.'/r.json';
    }],
    'prázdná sada' => [function (string $dir) {
        File::put($dir.'/r.json', '{"repeat":1,"cases":[]}');

        return $dir.'/r.json';
    }],
    'repeat 0' => [function (string $dir) {
        File::put($dir.'/r.json', '{"repeat":0,"cases":[{"id":"a"}]}');

        return $dir.'/r.json';
    }],
    'položka bez počtu tvrzení' => [function (string $dir) {
        File::put($dir.'/r.json', json_encode(['repeat' => 1, 'stopped' => null, 'spent_microusd' => 0, 'cases' => [singleCase([awaitingRun(1, [['id' => 'a:1', 'kind' => 'conversation', 'variant' => null]])])]], JSON_THROW_ON_ERROR));

        return $dir.'/r.json';
    }],
    'chybí klíče' => [function (string $dir) {
        File::put($dir.'/r.json', '{"cases":[{"id":"a"}]}');

        return $dir.'/r.json';
    }],
]);

it('tajemství v důvodu soudce se do závěru nedostane', function () {
    $report = writeConcludeReport($this->dir, [singleCase([awaitingRun(1, [conversationJudgment('a:1')])])]);
    $secret = 'sk-'.str_repeat('a', 40);
    config(['ai.fixture_api_key' => $secret]);
    $verdicts = writeConcludeVerdicts($this->dir, [verdictRow('a:1', 'fails', "Klíč {$secret} v odpovědi.")]);

    $this->artisan('evals:conclude', ['report' => $report, 'verdicts' => $verdicts, '--markdown' => $this->markdown])->assertExitCode(1);

    expect(File::get($this->dir.'/'.REPORT_NAME.'.concluded.json'))->not->toContain($secret)
        ->and(File::get($this->markdown))->not->toContain($secret);
});

it('běh čekající na soudce v evals:run není úspěch a souhrn to říká', function () {
    $runs = [awaitingRun(1, [conversationJudgment('a:1')])];
    $suite = new SuiteReport([['id' => 'a', 'kind' => 'turn']], ['a' => $runs], 1, null, 200);

    expect($suite->cases()[0])->toMatchArray(['pass_k' => null, 'awaiting_judge' => 1])
        ->and($suite->passKText($suite->cases()[0]))->toBe('čeká na soudce')
        ->and($suite->passed())->toBeFalse()
        ->and($suite->summary()['awaiting_judge'])->toBe(1)
        ->and(MarkdownSummary::of($suite, 'm'))->toContain('Čeká na soudce: **1** položek')->toContain('| a | čeká na soudce |');
});

it('verdikt jen k části tvrzení není úspěch', function () {
    $report = writeConcludeReport($this->dir, [singleCase([awaitingRun(1, [sentenceJudgment('v:1', null, claims: 2)])])]);
    $verdicts = writeConcludeVerdicts($this->dir, [verdictRow('v:1', 'holds')]);

    $this->artisan('evals:conclude', ['report' => $report, 'verdicts' => $verdicts])->assertExitCode(1);

    expect(concludedReport($this->dir)['cases'][0]['results'][0])->toMatchArray(['failures' => ['neposouzeno: soudce neposoudil všechna tvrzení'], 'not_judged' => 1]);
});

it('verdikt, který soudce vrátil v neúplném tvaru, je neposouzeno', function (array $row, string $reason) {
    $report = writeConcludeReport($this->dir, [singleCase([awaitingRun(1, [conversationJudgment('a:1')])])]);

    $this->artisan('evals:conclude', ['report' => $report, 'verdicts' => writeConcludeVerdicts($this->dir, [$row])])->assertExitCode(1);

    expect(concludedReport($this->dir)['cases'][0]['results'][0]['failures'])->toBe(["neposouzeno: {$reason}"]);
})->with([
    'judged bez verdiktů' => [[...verdictRow('a:1', 'holds', 'Nic.'), 'sol_verdicts' => []], 'Nic.'],
    'nečitelné tvrzení' => [[...verdictRow('a:1', 'holds'), 'sol_verdicts' => [['claim' => 1, 'verdict' => 'holds']]], 'verdikt soudce nejde přečíst'],
    'neznámý verdikt' => [verdictRow('a:1', 'HOLDS'), 'verdikt soudce nejde přečíst'],
]);

it('položka, kterou soudce vrátil dvakrát, je neposouzeno', function () {
    $report = writeConcludeReport($this->dir, [singleCase([awaitingRun(1, [conversationJudgment('a:1')])])]);
    $verdicts = writeConcludeVerdicts($this->dir, [verdictRow('a:1', 'fails'), verdictRow('a:1', 'holds')]);

    $this->artisan('evals:conclude', ['report' => $report, 'verdicts' => $verdicts])->assertExitCode(1);

    expect(concludedReport($this->dir)['cases'][0]['results'][0])->toMatchArray(['failures' => ['neposouzeno: soudce položku vrátil vícekrát'], 'not_judged' => 1]);
});

it('položku s týmž id ve dvou variantách počítá v neposouzených jednou, ale obě neprojdou', function () {
    $details = ['variants' => ['a' => ['claim_ids' => ['x'], 'failures' => []], 'b' => ['claim_ids' => ['x'], 'failures' => []]]];
    $report = writeConcludeReport($this->dir, [singleCase([awaitingRun(1, [sentenceJudgment('v:1', 'a'), sentenceJudgment('v:1', 'b')], $details)], kind: 'change_sentence')]);

    $this->artisan('evals:conclude', ['report' => $report, 'verdicts' => writeConcludeVerdicts($this->dir, [])])->assertExitCode(1);

    expect(concludedReport($this->dir)['cases'][0]['results'][0]['not_judged'])->toBe(1)
        ->and(concludedReport($this->dir)['cases'][0]['results'][0]['failures'])->toHaveCount(2);
});

it('tvrzení varianty bez id nezhodí tiše identitu, závěr skončí neposouzeno', function () {
    $details = ['variants' => ['a' => ['failures' => []]]];
    $report = writeConcludeReport($this->dir, [singleCase([awaitingRun(1, [sentenceJudgment('v:1', 'a')], $details)], kind: 'change_sentence')]);

    $this->artisan('evals:conclude', ['report' => $report, 'verdicts' => writeConcludeVerdicts($this->dir, [verdictRow('v:1', 'holds')]), '--markdown' => $this->markdown])->assertExitCode(1);

    expect(File::get($this->markdown))->toContain('**Neposouzeno:** report evalů má neznámý tvar')
        ->and(File::exists($this->dir.'/'.REPORT_NAME.'.concluded.json'))->toBeFalse();
});

it('čekající položky se shodným id souhrn evalů počítá jednou', function () {
    $runs = [awaitingRun(1, [sentenceJudgment('v:1', 'a'), sentenceJudgment('v:1', 'b')])];
    $suite = new SuiteReport([['id' => 'a', 'kind' => 'change_sentence']], ['a' => $runs], 1, null, 200);

    expect($suite->summary()['awaiting_judge'])->toBe(1);
});

it('nečitelný soubor verdiktů je neposouzeno v souhrnu', function () {
    $report = writeConcludeReport($this->dir, [singleCase([awaitingRun(1, [conversationJudgment('a:1')])])]);
    // Mimo sdílený svazek: Docker na něm práva souboru nevynucuje.
    $verdicts = (string) tempnam(sys_get_temp_dir(), 'verdicts');
    File::put($verdicts, File::get(writeConcludeVerdicts($this->dir, [verdictRow('a:1', 'holds')])));
    chmod($verdicts, 0);

    $this->artisan('evals:conclude', ['report' => $report, 'verdicts' => $verdicts, '--markdown' => $this->markdown])->assertExitCode(1);

    expect(File::get($this->markdown))->toContain('**Neposouzeno: 1 položek (soubor verdiktů nejde přečíst).**');
    File::delete($verdicts);
})->skip(fn () => function_exists('posix_geteuid') && posix_geteuid() === 0, 'root čte i soubor bez práv');

it('report, ze kterého nejde spočítat souhrn, skončí neposouzeno v souhrnu a bez závěru', function () {
    $run = [...awaitingRun(1, [conversationJudgment('a:1')]), 'cost_microusd' => ['x' => 1]];
    $report = writeConcludeReport($this->dir, [singleCase([$run])]);

    $this->artisan('evals:conclude', ['report' => $report, 'verdicts' => writeConcludeVerdicts($this->dir, [verdictRow('a:1', 'holds')]), '--markdown' => $this->markdown])->assertExitCode(1);

    expect(File::get($this->markdown))->toContain('**Neposouzeno:** report evalů má neznámý tvar')
        ->and(File::exists($this->dir.'/'.REPORT_NAME.'.concluded.json'))->toBeFalse();
});

it('úplný běh s holds neprojde, když sadu zastavil rozpočet', function () {
    $report = writeConcludeReport($this->dir, [singleCase([awaitingRun(1, [conversationJudgment('a:1')])])], repeat: 1, stopped: 'rozpočet');
    $verdicts = writeConcludeVerdicts($this->dir, [verdictRow('a:1', 'holds')]);

    $this->artisan('evals:conclude', ['report' => $report, 'verdicts' => $verdicts])->assertExitCode(1);

    expect(concludedReport($this->dir)['cases'][0]['pass_k'])->toBeTrue()
        ->and(concludedReport($this->dir)['stopped'])->toBe('rozpočet');
});

it('pojmenovaná metrika se sečte podle verdiktu a souhrn srovná případy; nejisté a neposouzené se nepočítá', function () {
    $measured = fn (string $id): array => [...conversationJudgment($id), 'variant' => 'unnecessary_clarification_avoided'];
    $tools = ['tools_called' => ['list_open_jobs', 'reply_customer'], 'check_findings' => ['„do koupelny“: oprava']];
    $report = writeConcludeReport($this->dir, [singleCase([
        awaitingRun(1, [$measured('q1'), conversationJudgment('c1')], $tools),
        awaitingRun(2, [$measured('q2')], ['tools_called' => ['reply_customer'], 'check_findings' => []]),
        awaitingRun(3, [$measured('q3')], $tools),
        awaitingRun(4, [$measured('q4')], $tools),
    ])], repeat: 4);
    $verdicts = writeConcludeVerdicts($this->dir, [verdictRow('q1', 'fails'), verdictRow('c1', 'fails'), verdictRow('q2', 'holds'), verdictRow('q3', 'unsure')]);

    $this->artisan('evals:conclude', ['report' => $report, 'verdicts' => $verdicts, '--markdown' => $this->markdown])->assertExitCode(1);

    $case = concludedReport($this->dir)['cases'][0];
    expect($case['measurements'])->toEqual(['tools_used' => 1.8, 'check_findings' => 0.8, 'model_calls' => 1, 'tokens_in' => 25, 'tokens_out' => 1, 'latency_ms' => 10, 'metrics' => ['unnecessary_clarification_avoided' => ['held' => 1, 'judged' => 2]]])
        ->and($case['passed_runs'])->toBe(1)
        ->and(File::get($this->markdown))->toContain('| a | 1,8 | 0,8 | 1,0 | 25 | 1 | 0,0 | unnecessary_clarification_avoided 1/2 |');
});

it('starší report bez tokenů cache jde uzavřít; vstupní tokeny neznáme, ostatní měření ano', function () {
    $run = array_diff_key(awaitingRun(1, [conversationJudgment('a:1')]), ['cache_read_tokens' => true, 'cache_write_tokens' => true]);
    $report = writeConcludeReport($this->dir, [singleCase([$run])], repeat: 1);
    $verdicts = writeConcludeVerdicts($this->dir, [verdictRow('a:1', 'holds')]);

    $this->artisan('evals:conclude', ['report' => $report, 'verdicts' => $verdicts, '--markdown' => $this->markdown])->assertExitCode(0);

    expect(concludedReport($this->dir)['cases'][0]['measurements'])->toMatchArray(['tokens_out' => 1, 'metrics' => []])
        ->and(array_intersect_key(concludedReport($this->dir)['cases'][0]['measurements'], ['check_findings' => 0, 'tokens_in' => 0]))->toBe(['check_findings' => null, 'tokens_in' => null])
        ->and(File::get($this->markdown))->toContain('| – | 1 | 0,0 | – |');
});
