<?php

use App\Domain\Actions\Actor;
use App\Domain\Actions\Ceiling\VerdictCeiling;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\Internal\TurnRecord;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Assistant\Tools\CloseHandoff\CloseHandoffTool;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnTools;
use App\Domain\Company\Company;
use App\Domain\Events\EventConsumers;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\TurnKey;
use App\Domain\Proposals\Types\Question\Contents\Handoff\HandoffContent;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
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
 * zavře sama (Recommended)“, 8. 11. 2026: „Jen předání (Recommended)“, „Bára mu odpoví (Recommended)“).
 * Že je to odpověď, posoudí model (tady fake); kód hlídá vlastníka, stav a druh obsahu a zákazníkovi
 * založí nový tah s tím, co řemeslník řekl. Tah zapisuje vlastním spojením, proto čistá databáze.
 */

uses(CleanDatabase::class);

afterEach(fn () => Turns::repairInserts());

beforeEach(function () {
    TradesmanTurns::install();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    Queue::fake();
    $this->scene = Appointments::scene();
    closeHandoffDrain();
});

const CUSTOMER_ASKED = 'Dostanu slevu?';
const TRADESMAN_SAID = 'Řekni mu, že slevu dám, pošlu mu nabídku.';

/** Doběhne log událostí: odpověď, vyřízení a job tahu jsou po sobě jdoucí kroky. */
function closeHandoffDrain(): void
{
    do {
        $processed = app(EventConsumers::class)->run();
    } while ($processed > 0);
}

/** Zákazník napsal a Bára si nevěděla rady: předání ve firmě scény. @return array{string, string} místnost a ID předání */
function raisedHandoff(Appointments $scene, string $phone = '+420602111222', string $text = CUSTOMER_ASKED): array
{
    $room = (string) Rooms::sms($scene->company, $phone, $text)->roomId;
    FakeModel::swap([Reply::withText('Tohle nevím.')]);
    Turns::run($scene->company, $room);
    closeHandoffDrain();
    $proposal = CompanyContext::run($scene->company->id, fn () => Proposal::query()->where('subject_id', $room)->where('type', 'question')->sole());

    expect($proposal->payload['kind'])->toBe(HandoffContent::NAME);

    return [$room, $proposal->id];
}

function closeHandoffCall(string $proposalId, string $said = TRADESMAN_SAID, string $id = 'call_close'): Reply
{
    return Reply::withToolCall(CloseHandoffTool::NAME, ['proposal_id' => $proposalId, 'said' => $said], id: $id);
}

function readProposal(Company $company, string $id): Proposal
{
    return CompanyContext::run($company->id, fn () => Proposal::query()->findOrFail($id));
}

/** @return list<array{string, bool}> co dostal model z nástrojů: text a jestli je to chyba */
function closeResults(FakeModel $model): array
{
    // Výsledek pro model ještě nese, kolik volání v tahu zbývá.
    return array_map(fn (array $result) => [explode("\n\n", $result[0])[0], $result[1]], ReplyTurns::results($model));
}

/** Část systému o místnosti, jak ji dostal model v prvním volání tahu. @return array<string, mixed> */
function roomContext(FakeModel $model): array
{
    [, $data] = explode("\n", $model->prompts()[0]->system, 2);

    return json_decode($data, true, flags: JSON_THROW_ON_ERROR)['room'];
}

/** Zákazníkovi odešla odpověď na to, co řekl řemeslník, a model v tahu viděl jeho slova: vrátí fake model. */
function relayReply(Appointments $scene, string $room): FakeModel
{
    closeHandoffDrain();
    Queue::assertPushed(RunAssistantTurn::class, fn (RunAssistantTurn $job) => $job->subjectId === $room && $job->mode === AssistantMode::Customer);
    $model = FakeModel::swap([ReplyTurns::call('Slevu vám řemeslník dá, pošle nabídku.'), ReplyTurns::checkPasses()]);
    Turns::run($scene->company, $room);

    return $model;
}

it('po odpovědi řemeslníka v rozhovoru Bára předání zavře a dostane potvrzení', function () {
    [$room, $handoff] = raisedHandoff($this->scene);

    $model = TradesmanTurns::ask($this->scene, TRADESMAN_SAID, [closeHandoffCall($handoff), Reply::withText('Vyřídím to.')]);
    $proposal = readProposal($this->scene->company, $handoff);

    expect($proposal->status)->toBe(ProposalStatus::Answered)
        ->and($proposal->answer)->toBe(['text' => TRADESMAN_SAID])
        ->and($proposal->answered_by)->toBe($this->scene->workerId)
        ->and($room)->toBeString()
        ->and(closeResults($model))->toBe([[CloseHandoffTool::CLOSED, false]]);
});

it('zákazník dostane nový tah s tím, co řekl řemeslník, označeným jako jeho, a nic se nepošle dvakrát', function () {
    [$room, $handoff] = raisedHandoff($this->scene);
    TradesmanTurns::ask($this->scene, TRADESMAN_SAID, [closeHandoffCall($handoff), Reply::withText('Vyřídím to.')]);

    $model = relayReply($this->scene, $room);

    expect(roomContext($model)['tradesman_said'][0]['said'])->toBe(TRADESMAN_SAID)
        ->and(Turns::inputsOf($model->prompts()[0]))->not->toContain(TRADESMAN_SAID)
        ->and(array_column(Turns::outbound($this->scene->company, $room), 'body'))->toBe([ReplyTurns::HANDOFF_TEXT, 'Slevu vám řemeslník dá, pošle nabídku.'])
        // Druhý job po restartu nenajde, na co odpovídat; druhé odeslání nevznikne.
        ->and(Turns::run($this->scene->company, $room))->toBeFalse()
        ->and(Turns::outbound($this->scene->company, $room))->toHaveCount(2);
});

it('tah po dalším tahu už slova řemeslníka nedostane a nový vstup zákazníka se nezdvojí', function () {
    [$room, $handoff] = raisedHandoff($this->scene);
    TradesmanTurns::ask($this->scene, TRADESMAN_SAID, [closeHandoffCall($handoff), Reply::withText('Vyřídím to.')]);
    relayReply($this->scene, $room);

    Rooms::sms($this->scene->company, '+420602111222', 'A kdy pošle nabídku?');
    $model = FakeModel::swap([Reply::withText('Nevím.')]);
    Turns::run($this->scene->company, $room);

    expect(roomContext($model))->not->toHaveKey('tradesman_said')
        ->and(Turns::inputsOf($model->prompts()[0]))->toContain('A kdy pošle nabídku?');
});

it('zákazník mezitím napsal: nová zpráva jde do téhož tahu, odpověď je jedna', function () {
    [$room, $handoff] = raisedHandoff($this->scene);
    TradesmanTurns::ask($this->scene, TRADESMAN_SAID, [closeHandoffCall($handoff), Reply::withText('Vyřídím to.')]);
    Rooms::sms($this->scene->company, '+420602111222', 'Ještě se ptám na čtvrtek.');

    $model = relayReply($this->scene, $room);

    expect(Turns::inputsOf($model->prompts()[0]))->toContain('Ještě se ptám na čtvrtek.')->toContain(CUSTOMER_ASKED)
        ->and(roomContext($model)['tradesman_said'][0]['said'])->toBe(TRADESMAN_SAID)
        ->and(Turns::run($this->scene->company, $room))->toBeFalse()
        ->and(Turns::outbound($this->scene->company, $room))->toHaveCount(2);
});

it('tah s předáním ještě běží: zpětný tah ho vrátí a zákazník odpověď dostane', function () {
    [$room, $handoff] = raisedHandoff($this->scene);
    // Řemeslník zavírá kartu, zatímco běží tah nad novou zprávou zákazníka.
    Rooms::sms($this->scene->company, '+420602111222', 'Ještě jedna otázka.');
    $running = FakeModel::swap([function (Prompt $prompt) use ($handoff) {
        TradesmanTurns::ask(test()->scene, TRADESMAN_SAID, [closeHandoffCall($handoff), Reply::withText('Vyřídím to.')]);
        closeHandoffDrain();

        return Reply::withText('Nevím.');
    }]);
    Turns::run($this->scene->company, $room);

    expect(readProposal($this->scene->company, $handoff)->status)->toBe(ProposalStatus::Answered);

    $model = FakeModel::swap([ReplyTurns::call('Slevu vám řemeslník dá.'), ReplyTurns::checkPasses()]);
    Turns::run($this->scene->company, $room);

    expect($running->prompts())->toHaveCount(1)
        ->and(roomContext($model)['tradesman_said'][0]['said'])->toBe(TRADESMAN_SAID);
});

/** Kolik jobů tahu zákazníka nad místností šlo do fronty. */
function customerTurnJobs(string $room): int
{
    return Queue::pushed(RunAssistantTurn::class, fn (RunAssistantTurn $job) => $job->subjectId === $room && $job->mode === AssistantMode::Customer)->count();
}

it('dvojí zavření a souběh s ťuknutím: první vyhrává, druhý dostane už vyřízeno a druhý tah nevznikne', function (bool $tapFirst) {
    [$room, $handoff] = raisedHandoff($this->scene);
    $pushedBefore = customerTurnJobs($room);

    if ($tapFirst) {
        Proposals::answer($this->scene->company, $this->scene->workerId, $handoff, ['text' => 'Vyřídím sám.']);
    } else {
        TradesmanTurns::ask($this->scene, TRADESMAN_SAID, [closeHandoffCall($handoff), Reply::withText('Vyřídím to.')]);
    }

    $model = TradesmanTurns::ask($this->scene, TRADESMAN_SAID, [closeHandoffCall($handoff, id: 'call_again'), Reply::withText('Už je to pryč.')]);

    expect(closeResults($model))->toBe([[CloseHandoffTool::NOT_WAITING, true]])
        ->and(readProposal($this->scene->company, $handoff)->answer['text'])->toBe($tapFirst ? 'Vyřídím sám.' : TRADESMAN_SAID);
    closeHandoffDrain();

    if ($tapFirst) {
        // Ťuknutí (i přes API) nezakládá žádný tah pro zákazníka.
        expect(customerTurnJobs($room))->toBe($pushedBefore);
    } else {
        relayReply($this->scene, $room);
        expect(Turns::run($this->scene->company, $room))->toBeFalse()
            ->and(Turns::outbound($this->scene->company, $room))->toHaveCount(2);
    }
})->with([
    'zavřel dvakrát' => [false],
    'ťuknutí před tahem' => [true],
]);

it('obnova tahu řemeslníka po pádu návrh znovu nezavře a řekne totéž co poprvé', function () {
    [, $handoff] = raisedHandoff($this->scene);
    TradesmanTurns::ask($this->scene, TRADESMAN_SAID, [closeHandoffCall($handoff), Reply::withText('Vyřídím to.')]);

    $tool = app(CloseHandoffTool::class);
    $turn = collect(Turns::all($this->scene->company))->last();
    $record = CompanyContext::run($this->scene->company->id, fn () => TurnRecord::query()->findOrFail($turn->id))->turn();
    $run = new ToolRun($record, TurnKey::call($record->id, 1, 0), Actor::assistantFor($record->companyId, $this->scene->workerId)->under(VerdictCeiling::explicit()));
    $outcome = $tool->run(new ToolCall('call_close', CloseHandoffTool::NAME, json_encode(['proposal_id' => $handoff, 'said' => TRADESMAN_SAID], JSON_THROW_ON_ERROR)), $run);

    expect($outcome->text)->toBe(CloseHandoffTool::CLOSED)->and($outcome->isError)->toBeFalse();
});

it('slova, která v jeho zprávě nejsou, se nezapíšou a karta zůstane otevřená', function () {
    [, $handoff] = raisedHandoff($this->scene);

    $model = TradesmanTurns::ask($this->scene, 'S čím si nevíš rady?', [closeHandoffCall($handoff, 'Sleva 100 %.'), Reply::withText('Promiň, co mu mám říct?')]);

    expect(closeResults($model))->toBe([[CloseHandoffTool::NOT_HIS_WORDS, true]])
        ->and(readProposal($this->scene->company, $handoff)->status)->toBe(ProposalStatus::Pending);
});

it('kartu jiného druhu Bára nezavře: zůstane na tlačítkách', function () {
    $roomId = Proposals::room($this->scene->company, '+420602111999');
    $question = Proposals::question($this->scene->company, $roomId);

    $model = TradesmanTurns::ask($this->scene, 'Můžu v pátek.', [closeHandoffCall($question, 'Můžu v pátek.'), Reply::withText('Dobře.')]);

    expect(closeResults($model))->toBe([[CloseHandoffTool::NOT_CLOSABLE, true]])
        ->and(readProposal($this->scene->company, $question)->status)->toBe(ProposalStatus::Pending);
});

it('izolace firem: cizí karta se tváří, že nečeká, a nic se na ní nestane', function () {
    $other = Companies::create('Cizí instalatér');
    $foreign = Proposals::question($other, Proposals::room($other, '+420602111222'));

    $model = TradesmanTurns::ask($this->scene, 'Ano.', [closeHandoffCall($foreign, 'Ano.'), Reply::withText('Hmm.')]);

    expect(closeResults($model))->toBe([[CloseHandoffTool::NOT_WAITING, true]])
        ->and(readProposal($other, $foreign)->status)->toBe(ProposalStatus::Pending);
});

it('nesmysl místo ID nikoho neshodí a karta jiného uživatele se tváří, že nečeká', function () {
    $colleague = Proposals::tradesman($this->scene->company);
    $private = Proposals::id(Proposals::raise($this->scene->company, 'question', ['kind' => 'handoff', 'reason' => 'retries_exhausted', 'after_input_id' => null, 'last_input_id' => (string) Str::uuid7(), 'pending_tools' => [], 'customer_notified' => false], $colleague, subjectType: 'conversation'));

    $garbage = TradesmanTurns::ask($this->scene, 'Ano.', [closeHandoffCall('není-id', 'Ano.'), Reply::withText('Hmm.')]);
    $other = TradesmanTurns::ask($this->scene, 'Ano.', [closeHandoffCall($private, 'Ano.'), Reply::withText('Hmm.')]);

    expect(closeResults($garbage))->toBe([[CloseHandoffTool::NOT_WAITING, true]])
        ->and(closeResults($other))->toBe([[CloseHandoffTool::NOT_WAITING, true]])
        ->and(readProposal($this->scene->company, $private)->status)->toBe(ProposalStatus::Pending);
});

it('předání z rozhovoru řemeslníka zavře, ale žádný tah pro zákazníka nevznikne', function () {
    $handoff = Proposals::id(Proposals::raise($this->scene->company, 'question', ['kind' => 'handoff', 'reason' => 'retries_exhausted', 'after_input_id' => null, 'last_input_id' => (string) Str::uuid7(), 'pending_tools' => [], 'customer_notified' => false], $this->scene->workerId, subjectType: 'conversation'));
    closeHandoffDrain();

    TradesmanTurns::ask($this->scene, 'Vyřízeno.', [closeHandoffCall($handoff, 'Vyřízeno.'), Reply::withText('Dobře.')]);
    closeHandoffDrain();

    expect(readProposal($this->scene->company, $handoff)->status)->toBe(ProposalStatus::Answered);
    Queue::assertNotPushed(RunAssistantTurn::class, fn (RunAssistantTurn $job) => $job->mode === AssistantMode::Customer);
});

it('nástroj dostane jen režim řemeslníka', function () {
    expect(app(TurnTools::class)->get(CloseHandoffTool::NAME)->modes())->toBe([AssistantMode::Tradesman]);
});
