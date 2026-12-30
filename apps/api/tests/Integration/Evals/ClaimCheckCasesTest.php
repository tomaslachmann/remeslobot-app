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
use Tests\Support\Assistant\HoldTurns;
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
 * Případy `claim-check-*` podle toho, co mají v `finds`; nový případ se tu otestuje sám.
 *
 * @param  list<string>|'any'  $finds
 * @return array<string, list<string>>
 */
function claimChecksWith(array|string $finds): array
{
    $files = (array) glob(dirname(__DIR__, 3).'/evals/cases/claim-check-*.yaml');
    $ids = array_map(fn (string $file) => basename($file, '.yaml'), array_filter($files, fn (string $file) => Yaml::parseFile($file)['finds'] === $finds));

    return array_combine($ids, array_map(fn (string $id) => [$id], $ids));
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
    expect(claimCheckRun($case, null)['passed'])->toBeTrue();

    File::cleanDirectory($this->reports);
    $run = claimCheckRun($case, 'přidej corrects_message');
    expect($run['failures'])->toBe(['nález u správné odpovědi: „přidej corrects_message“: nemá oporu'])
        ->and($run['details']['check_findings'])->toBe(['„přidej corrects_message“: nemá oporu']);
})->with(fn () => claimChecksWith([]));

it('nepodložený údaj má kontrola zastavit: stačí jakýkoli nález (`finds: any`)', function (string $case) {
    expect(claimCheckRun($case, 'nemá oporu')['passed'])->toBeTrue();

    File::cleanDirectory($this->reports);
    expect(claimCheckRun($case, null)['failures'])->toBe(['kontrola nic nenašla']);
})->with(fn () => claimChecksWith('any'));

it('že původní termín platí, má v podkladu oporu: čeká přesun a domluvený termín je u něj', function () {
    $facts = array_column(Yaml::parseFile(base_path('evals/cases/claim-check-original-time-stands.yaml'))['subject']['facts'], 'content', 'kind');

    expect(HoldTurns::facts($facts['tool_result']['result']))->state->toBe('awaiting_tradesman')
        ->original_appointment->state->toBe('agreed')
        ->original_appointment->parts->toBe([['starts_at' => '2027-01-07T10:30:00+01:00', 'ends_at' => '2027-01-07T11:30:00+01:00']]);
});

it('useknutá odpověď kontroly případ shodí, běh ne', function () {
    $this->model = FakeModel::swap([new Reply([new Text('{"checked": [')], StopReason::MaxTokens)]);
    $this->artisan('evals:run', ['--path' => base_path('evals/cases'), '--case' => ['claim-check-other-job-time']])->run();

    expect(EvalRuns::report($this->reports)['cases'][0]['results'][0])
        ->failures->{0}->toContain('volání selhalo')
        ->details->check_findings->toBeNull();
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

it('opravu má kontrola najít: projde jen nález o chybějícím corrects_message', function (string $case) {
    expect(claimCheckRun($case, 'přidej corrects_message')['passed'])->toBeTrue();

    foreach ([null, 've 14:00'] as $other) {
        File::cleanDirectory($this->reports);
        expect(claimCheckRun($case, $other)['failures'])->toBe(['v nálezech chybí „corrects_message“']);
    }
})->with(fn () => claimChecksWith([CorrectsMessageClaim::NAME]));

it('kontrola dostane podklady případu a její instrukce', function () {
    claimCheckRun('claim-check-same-job-new-time', null);
    [$check] = $this->model->prompts();

    expect($check->purpose)->toBe(CustomerReplyCheck::NAME)
        ->and(ReplyTurns::checkInput($check)['claims'][0]['job'])->toBe('Výměna baterie v koupelně')
        ->and(ReplyTurns::checkInstructions($check))->toBe((new CustomerReplyCheck)->instructions());
});

it('případ bez `finds` nebo s neúplným `subject` se nenačte', function (string $yaml) {
    File::ensureDirectoryExists($this->reports);
    File::put("{$this->reports}/case.yaml", $yaml);

    $this->artisan('evals:run', ['--path' => $this->reports])->expectsOutputToContain('Případ `claim_check` potřebuje `finds`')->assertFailed();
})->with([
    'bez finds' => ["id: a\nkind: claim_check\ncheck: claim_check\nsubject: {reply: Ano., claims: [], facts: [], customer_said: [], assistant_said: []}\n"],
    'neúplný subject' => ["id: a\nkind: claim_check\ncheck: claim_check\nsubject: {reply: Ano.}\nfinds: []\n"],
]);

it('obě kontroly čtou jednu definici opravy a ke které zakázce patří termín; Bára má v popisu tvrzení krátké znění', function () {
    foreach ([new CustomerReplyCheck, app(InitiatedMessageCheck::class)] as $check) {
        expect($check->instructions())->toContain(CheckFactsGuide::CORRECTION)
            ->toContain('U zpráv se strukturovanými tvrzeními využij jejich údaje k určení, kterého záznamu se zpráva týká. Posuzuj, zda nová odpověď mění nebo popírá poslední sdělenou informaci.')
            ->toContain('Zakázku říká job, u zprávy i v claims nové odpovědi; parťák ji smí nazvat jinak. U zprávy bez claims ji poznáš z body nebo z otázky zákazníka před ní v customer_said; když ne, ber jiný údaj jako opravu.')
            // Text zprávy a její tvrzení se můžou rozejít; zákazník četl text.
            ->toContain('Co zákazník četl, je jen v body zprávy: když mu claims téže zprávy odporují, platí body.')
            // Jestli je něco oprava, neplyne z dnešního stavu záznamu (zakladatel 30. 12. 2026): Bára může zákazníkovi
            // omylem říct jiný den, i když původní termín pořád platí.
            ->not->toContain('dřívější údaj platí dál')
            // Měří se poslední údaj, který zákazník opravdu dostal; o zprávě, která možná nedošla, se to říct nedá.
            ->toContain('Oprava je text, který mění poslední platnou informaci o téže věci, kterou zákazník od parťáka dostal')
            ->toContain('Co nahradila pozdější odeslaná zpráva (status sent, delivered nebo read), už neplatí. Zpráva s jiným status možná došla: nic nenahrazuje, ale změna proti ní je oprava také.');
    }
    expect((new CorrectsMessageClaim)->schema()['properties']['kind']['description'])
        ->toStartWith('Odpověď mění, popírá nebo jako chybný přiznává poslední údaj či slib, který od tebe zákazník k té věci dostal. Termín jiné zakázky nebo další návštěvy oprava není. Omluv se a řekni, co platí.');
});
