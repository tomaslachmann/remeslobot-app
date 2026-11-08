<?php

use App\Domain\Actions\Actor;
use App\Domain\Actions\Ceiling\VerdictCeiling;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\Internal\TurnRecord;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Assistant\Tools\CloseHandoff\CloseHandoffTool;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Company\Company;
use App\Domain\Events\EventConsumers;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\TurnKey;
use App\Domain\Proposals\Types\Question\Contents\Handoff\HandoffContent;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Proposals;
use Tests\Support\Rooms;

/*
 * Bára sama zavře předání podle odpovědi řemeslníka v rozhovoru (#616; zakladatel 7. 11. 2026: „Bára ji
 * zavře sama (Recommended)“, 8. 11. 2026: „Jen předání (Recommended)“). Že je to odpověď, posoudí model
 * (tady fake); kód hlídá vlastníka, stav a druh obsahu. Co dostane zákazník, řeší #731.
 * Tah zapisuje vlastním spojením, proto čistá databáze.
 */

uses(CleanDatabase::class);

afterEach(fn () => Turns::repairInserts());

beforeEach(function () {
    TradesmanTurns::install();
    Queue::fake();
    $this->scene = Appointments::scene();
});

const TRADESMAN_SAID = 'Řekni mu, že slevu dám, pošlu mu nabídku.';

/** Zákazník napsal a Bára si nevěděla rady; vrátí ID předání. */
function raisedHandoff(Appointments $scene): string
{
    $room = (string) Rooms::sms($scene->company, '+420602111222', 'Dostanu slevu?')->roomId;
    FakeModel::swap([Reply::withText('Tohle nevím.')]);
    Turns::run($scene->company, $room);
    $proposal = CompanyContext::run($scene->company->id, fn () => Proposal::query()->where('subject_id', $room)->where('type', 'question')->sole());

    expect($proposal->payload['kind'])->toBe(HandoffContent::NAME);

    return $proposal->id;
}

/** Předání, které vzniklo v rozhovoru uživatele (bez místnosti); vrátí ID. */
function conversationHandoff(Appointments $scene, string $userId): string
{
    return Proposals::id(Proposals::raise($scene->company, 'question', ['kind' => 'handoff', 'reason' => 'retries_exhausted', 'after_input_id' => null, 'last_input_id' => (string) Str::uuid7(), 'pending_tools' => [], 'customer_notified' => false], $userId, subjectType: 'conversation'));
}

function closeHandoffCall(string $proposalId, string $said = TRADESMAN_SAID, string $id = 'call_close'): Reply
{
    return Reply::withToolCall(CloseHandoffTool::NAME, ['proposal_id' => $proposalId, 'said' => $said], id: $id);
}

function closeResults(FakeModel $model): array
{
    // Výsledek pro model ještě nese, kolik volání v tahu zbývá.
    return array_map(fn (array $result) => [explode("\n\n", $result[0])[0], $result[1]], ReplyTurns::results($model));
}

function readProposal(Company $company, string $id): Proposal
{
    return CompanyContext::run($company->id, fn () => Proposal::query()->findOrFail($id));
}

it('po odpovědi řemeslníka v rozhovoru Bára předání zavře a řemeslníkovi po pravdě řekne, že zákazník se to sám nedozví', function () {
    $handoff = raisedHandoff($this->scene);

    $model = TradesmanTurns::ask($this->scene, TRADESMAN_SAID, [closeHandoffCall($handoff), Reply::withText('Hotovo.')]);
    $proposal = readProposal($this->scene->company, $handoff);

    expect($proposal->status)->toBe(ProposalStatus::Answered)
        ->and($proposal->answer)->toBe(['text' => TRADESMAN_SAID])
        ->and($proposal->answered_by)->toBe($this->scene->workerId)
        ->and(closeResults($model))->toBe([[CloseHandoffTool::CLOSED, false]]);
});

it('zavřením se k zákazníkovi nic nespustí: žádný tah pro něj nevznikne', function () {
    $handoff = raisedHandoff($this->scene);
    TradesmanTurns::ask($this->scene, TRADESMAN_SAID, [closeHandoffCall($handoff), Reply::withText('Hotovo.')]);
    app(EventConsumers::class)->run();

    Queue::assertNotPushed(RunAssistantTurn::class, fn (RunAssistantTurn $job) => $job->mode === AssistantMode::Customer);
});

it('dvojí zavření i ťuknutí před zavřením: první vyhrává, druhý dostane, že už nečeká', function (bool $tapFirst) {
    $handoff = raisedHandoff($this->scene);

    if ($tapFirst) {
        Proposals::answer($this->scene->company, $this->scene->workerId, $handoff, ['text' => 'Vyřídím sám.']);
    } else {
        TradesmanTurns::ask($this->scene, TRADESMAN_SAID, [closeHandoffCall($handoff), Reply::withText('Hotovo.')]);
    }

    $model = TradesmanTurns::ask($this->scene, TRADESMAN_SAID, [closeHandoffCall($handoff, id: 'call_again'), Reply::withText('Už je to pryč.')]);

    expect(closeResults($model))->toBe([[CloseHandoffTool::NOT_WAITING, true]])
        ->and(readProposal($this->scene->company, $handoff)->answer['text'])->toBe($tapFirst ? 'Vyřídím sám.' : TRADESMAN_SAID);
})->with(['zavřel dvakrát' => [false], 'ťuknutí dřív' => [true]]);

it('obnova tahu po pádu návrh znovu nezavře a řekne totéž co poprvé', function () {
    $handoff = raisedHandoff($this->scene);
    TradesmanTurns::ask($this->scene, TRADESMAN_SAID, [closeHandoffCall($handoff), Reply::withText('Hotovo.')]);
    $turn = collect(Turns::all($this->scene->company))->last();
    $record = CompanyContext::run($this->scene->company->id, fn () => TurnRecord::query()->findOrFail($turn->id))->turn();
    $run = new ToolRun($record, TurnKey::call($record->id, 1, 0), Actor::assistantFor($record->companyId, $this->scene->workerId)->under(VerdictCeiling::explicit()));

    $outcome = app(CloseHandoffTool::class)->run(new ToolCall('call_close', CloseHandoffTool::NAME, json_encode(['proposal_id' => $handoff, 'said' => TRADESMAN_SAID], JSON_THROW_ON_ERROR)), $run);

    expect($outcome->text)->toBe(CloseHandoffTool::CLOSED)->and($outcome->isError)->toBeFalse();
});

it('slova, která v jeho zprávě nejsou, se nezapíšou a předání dál čeká', function () {
    $handoff = raisedHandoff($this->scene);

    $model = TradesmanTurns::ask($this->scene, 'S čím si nevíš rady?', [closeHandoffCall($handoff, 'Sleva 100 %.'), Reply::withText('Co mu mám říct?')]);

    expect(closeResults($model))->toBe([[CloseHandoffTool::NOT_HIS_WORDS, true]])
        ->and(readProposal($this->scene->company, $handoff)->status)->toBe(ProposalStatus::Pending);
});

it('jeden znak z jeho zprávy jako odpověď neprojde', function () {
    $handoff = raisedHandoff($this->scene);

    $model = TradesmanTurns::ask($this->scene, 'S čím si nevíš rady?', [closeHandoffCall($handoff, 'S'), Reply::withText('Co mu mám říct?')]);

    expect(closeResults($model)[0][1])->toBeTrue()
        ->and(readProposal($this->scene->company, $handoff)->status)->toBe(ProposalStatus::Pending);
});

it('otázku jiného druhu Bára nezavře, zůstane na tlačítkách', function () {
    $question = Proposals::question($this->scene->company, Proposals::room($this->scene->company, '+420602111999'));

    $model = TradesmanTurns::ask($this->scene, 'Můžu v pátek.', [closeHandoffCall($question, 'Můžu v pátek.'), Reply::withText('Dobře.')]);

    expect(closeResults($model))->toBe([[CloseHandoffTool::NOT_CLOSABLE, true]])
        ->and(readProposal($this->scene->company, $question)->status)->toBe(ProposalStatus::Pending);
});

it('izolace firem: cizí návrh je, jako by nečekal, a nic se na něm nestane', function () {
    $other = Companies::create('Cizí instalatér');
    $foreign = Proposals::question($other, Proposals::room($other, '+420602111222'));

    $model = TradesmanTurns::ask($this->scene, 'Ano.', [closeHandoffCall($foreign, 'Ano.'), Reply::withText('Dobře.')]);

    expect(closeResults($model))->toBe([[CloseHandoffTool::NOT_WAITING, true]])
        ->and(readProposal($other, $foreign)->status)->toBe(ProposalStatus::Pending);
});

it('neplatné ID nic neshodí a předání z rozhovoru kolegy je, jako by nečekalo', function () {
    $private = conversationHandoff($this->scene, Proposals::tradesman($this->scene->company));

    $garbage = TradesmanTurns::ask($this->scene, 'Ano.', [closeHandoffCall('není-id', 'Ano.'), Reply::withText('Dobře.')]);
    $colleague = TradesmanTurns::ask($this->scene, 'Ano.', [closeHandoffCall($private, 'Ano.'), Reply::withText('Dobře.')]);

    expect(closeResults($garbage))->toBe([[CloseHandoffTool::NOT_WAITING, true]])
        ->and(closeResults($colleague))->toBe([[CloseHandoffTool::NOT_WAITING, true]])
        ->and(readProposal($this->scene->company, $private)->status)->toBe(ProposalStatus::Pending);
});

it('předání z jeho vlastního rozhovoru zavře, i když žádnou místnost nemá', function () {
    $handoff = conversationHandoff($this->scene, $this->scene->workerId);

    TradesmanTurns::ask($this->scene, 'Vyřízeno.', [closeHandoffCall($handoff, 'Vyřízeno.'), Reply::withText('Dobře.')]);

    expect(readProposal($this->scene->company, $handoff)->status)->toBe(ProposalStatus::Answered);
});
