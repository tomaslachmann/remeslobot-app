<?php

use App\Domain\Actions\Actor;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Decisions\Propose\ProposeDecision;
use App\Domain\Assistant\Subjects\Conversation\ConversationTurnSubject;
use App\Domain\Assistant\Subjects\TurnSubjects;
use App\Domain\Assistant\Tools\CardInResult\CardInResult;
use App\Domain\Assistant\Tools\CommandCards\CommandCards;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Proposals\Commands\MergePersons\MergePersonsCommand;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\TurnKey;
use App\Domain\Proposals\Types\CommandCall;
use App\Support\Tenancy\CompanyContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\CardInResults;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\People;

/*
 * Společná kostra nástrojů `propose_*` (review #1424 S1, #1427 L1 a L2): karta z nástroje ve firmě tahu, obnovený
 * tah druhou kartu nezaloží. S `$replacing` stejná čekající karta druhou nepustí a jiná se stáhne dřív, než nová
 * vznikne; když ji řemeslník mezitím vyřídil, nová nevznikne. Příkaz je tu sloučení lidí jen jako platný příkaz
 * karty (totéž = stejný `from_person_id`); jeho pravidla testuje `ProposePersonMergeTest`. S `cardInResult` nese
 * výsledek text karty (#1685): nové, obnovené i stejné čekající, nikdy stažené; bez něj výsledek jako dřív.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    TradesmanTurns::install();
    $this->scene = Appointments::scene();
    $this->novak = People::create($this->scene->company, 'Jan Novák', '+420602111222');
    $this->svoboda = People::create($this->scene->company, 'Karel Svoboda', '+420603333444');
    Turns::drainEvents();
});

afterEach(fn () => Turns::repairInserts());

/** Volání v rozhovoru řemeslníka scény; `$step` odliší volání různých tahů. */
function cardsRun(Appointments $scene, int $step): ToolRun
{
    $turn = new AssistantTurn('01a20000-0000-7000-8000-00000000000'.$step, $scene->company->id, AssistantMode::Tradesman, ConversationTurnSubject::NAME, $scene->workerId, null, (string) Str::uuid7(), 'test-1', CarbonImmutable::now());

    return new ToolRun($turn, TurnKey::call($turn->id, 1, 0), Actor::assistantFor($scene->company->id, $scene->workerId));
}

/** Karta sloučení `$from` do `$into` na subjektu tahu; text karty skládá příkaz. */
function mergeCard(ToolRun $run, string $from, string $into): Closure
{
    return function () use ($run, $from, $into): Deferral {
        $input = ['from_person_id' => $from, 'into_person_id' => $into];

        return new Deferral(app(TurnSubjects::class)->proposalSubjectOf($run->turn), (string) app(MergePersonsCommand::class)->text($input), new CommandCall(MergePersonsCommand::NAME, $input));
    };
}

/** Pole vstupu, podle kterých karta sloučení nahradí čekající: totéž je sloučení téhož člověka. */
const REPLACING_MERGES = ['from_person_id'];

/** @return list<array{into: string, status: string}> karty sloučení firmy v pořadí vzniku */
function mergeCardStates(Appointments $scene): array
{
    return CompanyContext::run($scene->company->id, fn () => Proposal::query()->where('payload->command->type', MergePersonsCommand::NAME)->orderBy('created_at')->get()
        ->map(fn (Proposal $card) => ['into' => $card->payload['command']['input']['into_person_id'], 'status' => $card->status->value])->all());
}

it('nová karta nahradí čekající kartu téhož příkazu: stará se stáhne, čeká jen nová', function () {
    $cards = app(CommandCards::class);
    $first = cardsRun($this->scene, 1);
    $cards->raise(new ToolCall('call_a', 'propose_test', '{}'), $first, mergeCard($first, $this->scene->customerId, $this->novak), 'Nešlo to');
    $second = cardsRun($this->scene, 2);

    $outcome = $cards->raise(new ToolCall('call_b', 'propose_test', '{}'), $second, mergeCard($second, $this->scene->customerId, $this->svoboda), 'Nešlo to', REPLACING_MERGES);

    expect([$outcome->text, $outcome->isError])->toBe([ProposeDecision::PENDING.' '.CommandCards::REPLACED, false])
        ->and(mergeCardStates($this->scene))->toBe([['into' => $this->novak, 'status' => 'withdrawn'], ['into' => $this->svoboda, 'status' => 'pending']]);
});

it('stejná čekající karta druhou nepustí a nic se nestáhne', function () {
    $cards = app(CommandCards::class);
    $first = cardsRun($this->scene, 1);
    $cards->raise(new ToolCall('call_a', 'propose_test', '{}'), $first, mergeCard($first, $this->scene->customerId, $this->novak), 'Nešlo to', REPLACING_MERGES);
    $second = cardsRun($this->scene, 2);

    $outcome = $cards->raise(new ToolCall('call_b', 'propose_test', '{}'), $second, mergeCard($second, $this->scene->customerId, $this->novak), 'Nešlo to', REPLACING_MERGES);

    expect([$outcome->text, $outcome->isError, $outcome->proposalId])->toBe([ProposeDecision::PENDING, false, null])
        ->and(mergeCardStates($this->scene))->toBe([['into' => $this->novak, 'status' => 'pending']]);
});

it('starou kartu, kterou řemeslník mezitím vyřídil, nová nenahradí a model ví proč', function () {
    $cards = app(CommandCards::class);
    $first = cardsRun($this->scene, 1);
    $old = $cards->raise(new ToolCall('call_a', 'propose_test', '{}'), $first, mergeCard($first, $this->scene->customerId, $this->novak), 'Nešlo to')->proposalId;
    // Souhlas projde mezi tím, co kostra kartu najde jako čekající, a jejím stažením (jiné spojení, mimo transakci tahu).
    Proposal::retrieved(function (Proposal $card) use (&$old) {
        if ($card->id === $old) {
            DB::connection('pgsql_owner')->table('proposals')->where('id', $old)->update(['status' => 'answered', 'answer' => '{"decision":"approve"}', 'answered_at' => now()]);
            $old = null;
        }
    });
    $second = cardsRun($this->scene, 2);

    $outcome = $cards->raise(new ToolCall('call_b', 'propose_test', '{}'), $second, mergeCard($second, $this->scene->customerId, $this->svoboda), 'Nešlo to', REPLACING_MERGES);

    expect([$outcome->text, $outcome->isError])->toBe([CommandCards::DECIDED_MEANWHILE, true])
        ->and(mergeCardStates($this->scene))->toBe([['into' => $this->novak, 'status' => 'answered']]);
});

it('obnovené volání vrátí uloženou kartu a nic dalšího nestáhne ani nezaloží', function () {
    $cards = app(CommandCards::class);
    $run = cardsRun($this->scene, 1);
    $call = new ToolCall('call_a', 'propose_test', '{}');

    $first = $cards->raise($call, $run, mergeCard($run, $this->scene->customerId, $this->novak), 'Nešlo to', REPLACING_MERGES);
    $again = $cards->raise($call, $run, fn () => throw new LogicException('Obnovený tah kartu znovu neskládá.'), 'Nešlo to', REPLACING_MERGES);

    expect([$again->text, $again->proposalId])->toBe([$first->text, $first->proposalId])
        ->and(mergeCardStates($this->scene))->toBe([['into' => $this->novak, 'status' => 'pending']]);
});

it('když nástroj kartu nesloží, nic se nestáhne a výsledek jde modelu beze změny', function () {
    $cards = app(CommandCards::class);
    $first = cardsRun($this->scene, 1);
    $cards->raise(new ToolCall('call_a', 'propose_test', '{}'), $first, mergeCard($first, $this->scene->customerId, $this->novak), 'Nešlo to');

    $outcome = $cards->raise(new ToolCall('call_b', 'propose_test', '{}'), cardsRun($this->scene, 2), fn () => ToolOutcome::error('Nic se nenavrhlo.'), 'Nešlo to', REPLACING_MERGES);

    expect([$outcome->text, $outcome->isError])->toBe(['Nic se nenavrhlo.', true])
        ->and(mergeCardStates($this->scene))->toBe([['into' => $this->novak, 'status' => 'pending']]);
});

/** Text uložené karty `$id`. */
function mergeCardText(Appointments $scene, ?string $id): string
{
    return (string) CompanyContext::run($scene->company->id, fn () => data_get(Proposal::query()->find($id)?->payload, 'text'));
}

it('s cardInResult nese výsledek text karty: nové, nahrazující (ne stažené), stejné čekající i obnovené; chyba bez textu (#1685)', function () {
    $cards = app(CommandCards::class);
    $onCard = fn (string $said, ?string $id): string => CardInResults::said(mergeCardText($this->scene, $id), $said);
    $first = cardsRun($this->scene, 1);
    $call = new ToolCall('call_a', 'propose_test', '{}');
    $raised = $cards->raise($call, $first, mergeCard($first, $this->scene->customerId, $this->novak), 'Nešlo to', REPLACING_MERGES, cardInResult: true);
    $restored = $cards->raise($call, $first, fn () => throw new LogicException('Obnovený tah kartu znovu neskládá.'), 'Nešlo to', REPLACING_MERGES, cardInResult: true);
    $second = cardsRun($this->scene, 2);
    $replacing = $cards->raise(new ToolCall('call_b', 'propose_test', '{}'), $second, mergeCard($second, $this->scene->customerId, $this->svoboda), 'Nešlo to', REPLACING_MERGES, cardInResult: true);
    $third = cardsRun($this->scene, 3);
    $same = $cards->raise(new ToolCall('call_c', 'propose_test', '{}'), $third, mergeCard($third, $this->scene->customerId, $this->svoboda), 'Nešlo to', REPLACING_MERGES, cardInResult: true);
    $failed = $cards->raise(new ToolCall('call_d', 'propose_test', '{}'), cardsRun($this->scene, 4), fn () => ToolOutcome::error('Nic se nenavrhlo.'), 'Nešlo to', REPLACING_MERGES, cardInResult: true);

    expect([$raised->text, $raised->isError])->toBe([$onCard(ProposeDecision::PENDING, $raised->proposalId), false])
        ->and($raised->text)->toContain('Jan Novák')
        ->and([$restored->text, $restored->proposalId])->toBe([$raised->text, $raised->proposalId])
        ->and($replacing->text)->toBe($onCard(ProposeDecision::PENDING.' '.CommandCards::REPLACED, $replacing->proposalId))
        ->and($replacing->text)->toContain('Karel Svoboda')->not->toContain('Jan Novák')
        ->and([$same->text, $same->isError, $same->proposalId])->toBe([$onCard(ProposeDecision::PENDING, $replacing->proposalId), false, null])
        ->and([$failed->text, $failed->isError])->toBe(['Nic se nenavrhlo.', true])
        ->and(mergeCardStates($this->scene))->toBe([['into' => $this->novak, 'status' => 'withdrawn'], ['into' => $this->svoboda, 'status' => 'pending']]);
});

it('karta bez textu nebo s prázdným textem: výsledek beze změny, bez pádu; výsledek s textem se v paměti přehraje jen vstupem (#1685)', function (?array $payload) {
    $card = $payload === null ? null : (new Proposal)->forceFill(['payload' => $payload]);
    $pending = new ToolOutcome(ProposeDecision::PENDING);

    $outcome = CardInResult::waiting($pending, $card);

    expect([$outcome->text, $outcome->isError, $outcome->memory->replaysInputOnly])->toBe([ProposeDecision::PENDING, false, false])
        ->and(CardInResult::waiting($pending, (new Proposal)->forceFill(['payload' => ['text' => 'Zapsat platbu?']]))->memory->replaysInputOnly)->toBeTrue();
})->with([
    'žádná karta' => [null],
    'bez textu' => [['command' => ['type' => 'x', 'input' => []]]],
    'prázdný text' => [['text' => '', 'command' => ['type' => 'x', 'input' => []]]],
]);
