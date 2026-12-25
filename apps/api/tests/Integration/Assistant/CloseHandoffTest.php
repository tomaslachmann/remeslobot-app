<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Ceiling\VerdictCeiling;
use App\Domain\Actions\Result;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\FollowUp\CustomerFollowUp;
use App\Domain\Assistant\FollowUp\RunFollowUpTurn;
use App\Domain\Assistant\Internal\TurnRecord;
use App\Domain\Assistant\Tools\CloseHandoff\CloseHandoffTool;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Company\Company;
use App\Domain\Events\EventConsumers;
use App\Domain\People\Actions\SetReplyMode;
use App\Domain\People\ReplyMode;
use App\Domain\Proposals\Actions\AnswerInConversation;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Proposals\TurnKey;
use App\Domain\Proposals\Types\Question\Contents\Handoff\HandoffContent;
use App\Domain\Proposals\Types\Answer;
use App\Domain\Rooms\RoomCustomer;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Outbound;
use Tests\Support\Proposals;
use Tests\Support\Rooms;

/*
 * Bára sama zavře předání podle odpovědi řemeslníka v rozhovoru (#616; zakladatel 7. 11. 2026: „Bára ji
 * zavře sama (Recommended)“, 8. 11. 2026: „Jen předání (Recommended)“). Že je to odpověď, posoudí model
 * (tady fake); kód hlídá vlastníka, stav a druh obsahu. Co dostane zákazník, ukazuje `CustomerFollowUpTest` (#731).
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
    FakeModel::swap([Reply::withText('Tohle nevím.'), ReplyTurns::forcedFails()]);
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

function closeHandoffCall(string $proposalId, string $said = TRADESMAN_SAID, string $id = 'call_close', bool $tell = true): Reply
{
    return Reply::withToolCall(CloseHandoffTool::NAME, ['proposal_id' => $proposalId, 'said' => $said, 'tell_customer' => $tell], id: $id);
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

/** Akce rovnou, bez kontrol nástroje před ní. */
function closeInConversation(Actor $actor, string $proposalId): Result
{
    return app(Actions::class)->run($actor, new AnswerInConversation($proposalId, 'Vyřízeno.'), (string) Str::uuid7());
}

function userAssistant(Appointments $scene): Actor
{
    return Actor::assistantFor($scene->company->id, $scene->workerId)->under(VerdictCeiling::explicit());
}

/** Přepíše uložený obsah návrhu, jak by ho žádný nástroj nezaložil. */
function overwritePayload(string $id, array $payload): void
{
    DB::connection('pgsql_owner')->table('proposals')->where('id', $id)->update(['payload' => json_encode($payload, JSON_THROW_ON_ERROR)]);
}

/** Volání nástroje mimo průběh tahu, nad posledním tahem rozhovoru. */
function runCloseHandoff(Appointments $scene, string $proposalId, string $said): ToolOutcome
{
    $turn = collect(Turns::all($scene->company))->last();
    $record = CompanyContext::run($scene->company->id, fn () => TurnRecord::query()->findOrFail($turn->id))->turn();
    $run = new ToolRun($record, TurnKey::call($record->id, 1, 0), userAssistant($scene));

    return app(CloseHandoffTool::class)->run(new ToolCall('call_close', CloseHandoffTool::NAME, json_encode(['proposal_id' => $proposalId, 'said' => $said, 'tell_customer' => true], JSON_THROW_ON_ERROR)), $run);
}

function customerOfHandoff(Appointments $scene, string $handoff): string
{
    return (string) CompanyContext::run($scene->company->id, fn () => RoomCustomer::of(Proposal::query()->findOrFail($handoff)->subject_id));
}

function expectNotClosable(Appointments $scene, string $id, string $said = 'Můžu v pátek.'): void
{
    $model = TradesmanTurns::ask($scene, $said, [closeHandoffCall($id, $said), Reply::withText('Dobře.')]);

    $presented = CompanyContext::run($scene->company->id, fn () => DB::table('assistant_turn_steps')->where('kind', 'tool_result')->where('tool_name', CloseHandoffTool::NAME)->orderByDesc('created_at')->value('presented_proposal_ids'));

    expect(closeResults($model))->toBe([[CloseHandoffTool::NOT_CLOSABLE, true]])
        ->and(readProposal($scene->company, $id)->status)->toBe(ProposalStatus::Pending)
        // Krok nese kartu, se kterou tah jednal: jeho další věta na ni smí odpovědět (#2336).
        ->and(json_decode((string) $presented, true))->toBe([$id]);
}

it('po odpovědi řemeslníka v rozhovoru Bára předání zavře a dozví se, že to zákazníkovi předá', function () {
    $handoff = raisedHandoff($this->scene);

    $model = TradesmanTurns::ask($this->scene, TRADESMAN_SAID, [closeHandoffCall($handoff), Reply::withText('Hotovo.')]);
    $proposal = readProposal($this->scene->company, $handoff);

    expect($proposal->status)->toBe(ProposalStatus::Answered)
        ->and($proposal->answer)->toBe(['text' => TRADESMAN_SAID, 'message' => TRADESMAN_SAID, Answer::ENTRY => TradesmanTurns::lastSaid($this->scene)])
        ->and($proposal->answered_by)->toBe($this->scene->workerId)
        ->and(closeResults($model))->toBe([[CloseHandoffTool::closedFor(null), false]]);
});

it('zavřením vznikne pro zákazníka právě jeden navazující job', function () {
    app(EventConsumers::class)->run(); // konzument si založí kurzor (StartFrom::Now)
    $handoff = raisedHandoff($this->scene);
    TradesmanTurns::ask($this->scene, TRADESMAN_SAID, [closeHandoffCall($handoff), Reply::withText('Hotovo.')]);
    app(EventConsumers::class)->run();

    expect(Queue::pushed(RunFollowUpTurn::class, fn (RunFollowUpTurn $job) => $job->mode === AssistantMode::Customer && $job->proposalId === $handoff))->toHaveCount(1);
});

// Review #1853 B1: zavření předání větou na výsledek nečeká, proto po úspěchu další tah řemeslníka nevznikne (#802, #1821).
it('zavření předání nespustí další tah řemeslníka: výsledek je bez tahu a Bára odpoví jednou', function () {
    $handoff = raisedHandoff($this->scene);
    TradesmanTurns::ask($this->scene, TRADESMAN_SAID, [closeHandoffCall($handoff), Reply::withText('Hotovo.')]);
    Turns::drainEvents();
    $next = FakeModel::swap([]);
    TradesmanTurns::run($this->scene);
    $entries = TradesmanTurns::entries($this->scene);

    expect(array_values(array_map(fn (array $entry) => $entry[1], array_filter($entries, fn (array $entry) => $entry[0] === 'proposal_outcome'))))->toBe([[]])
        ->and($next->prompts())->toBe([])
        ->and(array_filter($entries, fn (array $entry) => $entry[0] === 'text_assistant'))->toHaveCount(1);
});

it('dvojí zavření i ťuknutí před zavřením: první vyhrává, druhý dostane, že už nečeká', function (bool $tapFirst) {
    $handoff = raisedHandoff($this->scene);

    if ($tapFirst) {
        Proposals::answer($this->scene->company, $this->scene->workerId, $handoff, ['text' => 'Vyřídím sám.']);
    } else {
        TradesmanTurns::ask($this->scene, TRADESMAN_SAID, [closeHandoffCall($handoff), Reply::withText('Hotovo.')]);
    }
    BlindFake::knows($handoff, 'test chyby: předání už je vyřízené a mezi čekajícími v promptu není; fake ho posílá znovu schválně a nástroj má říct, že nečeká');

    $model = TradesmanTurns::ask($this->scene, TRADESMAN_SAID, [closeHandoffCall($handoff, id: 'call_again'), Reply::withText('Už je to pryč.')]);

    expect(closeResults($model))->toBe([[CloseHandoffTool::NOT_WAITING, true]])
        ->and(readProposal($this->scene->company, $handoff)->answer['text'])->toBe($tapFirst ? 'Vyřídím sám.' : TRADESMAN_SAID);
})->with(['zavřel dvakrát' => [false], 'ťuknutí dřív' => [true]]);

it('obnova tahu po pádu návrh znovu nezavře a řekne totéž co poprvé', function () {
    $handoff = raisedHandoff($this->scene);
    TradesmanTurns::ask($this->scene, TRADESMAN_SAID, [closeHandoffCall($handoff), Reply::withText('Hotovo.')]);
    $outcome = runCloseHandoff($this->scene, $handoff, TRADESMAN_SAID);

    expect($outcome->text)->toBe(CloseHandoffTool::closedFor(null))->and($outcome->isError)->toBeFalse();
});

it('obnova tahu drží slib z chvíle zavření, i když překážka vznikla až potom', function () {
    $handoff = raisedHandoff($this->scene);
    TradesmanTurns::ask($this->scene, TRADESMAN_SAID, [closeHandoffCall($handoff), Reply::withText('Hotovo.')]);
    Outbound::silent($this->scene->company, customerOfHandoff($this->scene, $handoff));

    expect(runCloseHandoff($this->scene, $handoff, TRADESMAN_SAID)->text)->toBe(CloseHandoffTool::closedFor(null));
});

it('obnova tahu nic neslíbí, když slib při zavření nevznikl, i když překážka mezitím zmizela', function () {
    $handoff = raisedHandoff($this->scene);
    $customer = customerOfHandoff($this->scene, $handoff);
    Outbound::silent($this->scene->company, $customer);
    TradesmanTurns::ask($this->scene, TRADESMAN_SAID, [closeHandoffCall($handoff), Reply::withText('Hotovo.')]);
    CompanyActions::run($this->scene->company, new SetReplyMode($customer, ReplyMode::Normal));

    expect(runCloseHandoff($this->scene, $handoff, TRADESMAN_SAID)->text)->toBe(CloseHandoffTool::blockedFor(null, CustomerFollowUp::NOT_RELAYED));
});

it('slova, která v jeho zprávě nejsou, se nezapíšou a předání dál čeká', function () {
    $handoff = raisedHandoff($this->scene);

    $model = TradesmanTurns::ask($this->scene, 'S čím si nevíš rady?', [closeHandoffCall($handoff, 'Sleva 100 %.'), Reply::withText('Co mu mám říct?')]);

    expect(closeResults($model))->toBe([[CloseHandoffTool::NOT_HIS_WORDS, true]])
        ->and(readProposal($this->scene->company, $handoff)->status)->toBe(ProposalStatus::Pending);
});

it('důvod neprovedeného schválení nejsou řemeslníkova slova pro zákazníka', function () {
    $scene = $this->scene;
    Proposals::registerTestModules();
    $handoff = raisedHandoff($scene);
    $room = readProposal($scene->company, $handoff)->subject_id;
    $turn = Turns::finished($scene->company, AssistantMode::Customer, $room);
    app(EventConsumers::class)->run();
    $card = Proposals::id(Proposals::send($scene->company, Proposals::make('approval', [
        'text' => 'Poslat odpověď?',
        'command' => ['type' => 'test_command', 'input' => ['fail' => true]],
    ], $room, turnId: $turn)));
    expect(Proposals::answer($scene->company, $scene->workerId, $card, ['decision' => 'approve'])->ok())->toBeTrue();
    do {
        $processed = app(EventConsumers::class)->run();
    } while ($processed > 0);
    expect(readProposal($scene->company, $card)->outcome)->toBe(SettlementOutcome::Failed);
    $outbound = TradesmanTurns::outbound($scene->company);

    $model = FakeModel::swap([
        closeHandoffCall($handoff, 'Testovací příkaz odmítnut.'),
        Reply::withText('Odpověď se neposlala.'),
    ]);
    TradesmanTurns::run($scene);

    expect(closeResults($model))->toBe([[CloseHandoffTool::NOT_HIS_WORDS, true]])
        ->and(readProposal($scene->company, $handoff)->status)->toBe(ProposalStatus::Pending)
        ->and(TradesmanTurns::outbound($scene->company))->toBe($outbound);
    Queue::assertNotPushed(RunFollowUpTurn::class);
});

it('slova ze starší zprávy se nepočítají, platí jen zprávy z tohoto tahu', function () {
    $handoff = raisedHandoff($this->scene);
    TradesmanTurns::ask($this->scene, TRADESMAN_SAID, [Reply::withText('Promyslím to.')]);

    $model = TradesmanTurns::ask($this->scene, 'Co je nového?', [closeHandoffCall($handoff), Reply::withText('Co mu mám říct?')]);

    expect(closeResults($model))->toBe([[CloseHandoffTool::NOT_HIS_WORDS, true]])
        ->and(readProposal($this->scene->company, $handoff)->status)->toBe(ProposalStatus::Pending);
});

it('jeden znak z jeho zprávy jako odpověď neprojde, ani vícebajtový', function (string $said) {
    $handoff = raisedHandoff($this->scene);
    TradesmanTurns::ask($this->scene, 'S čím si nevíš rady?', [Reply::withText('Co mu mám říct?')]);

    // Přímo: schéma nástroje jeden znak zastaví dřív, tady jde o kontrolu v nástroji.
    $outcome = runCloseHandoff($this->scene, $handoff, $said);

    expect($outcome->text)->toBe(CloseHandoffTool::NOT_HIS_WORDS)
        ->and(readProposal($this->scene->company, $handoff)->status)->toBe(ProposalStatus::Pending);
})->with(['písmeno' => 'S', 'vícebajtový znak' => 'č', 'písmeno s nezlomitelnou mezerou' => "S\u{00A0}"]);

it('kousek jiného slova nejsou jeho slova, předání dál čeká', function (string $message, string $said) {
    $handoff = raisedHandoff($this->scene);

    $model = TradesmanTurns::ask($this->scene, $message, [closeHandoffCall($handoff, $said), Reply::withText('Co mu mám říct?')]);

    expect(closeResults($model))->toBe([[CloseHandoffTool::NOT_HIS_WORDS, true]])
        ->and(readProposal($this->scene->company, $handoff)->status)->toBe(ProposalStatus::Pending);
})->with([
    'začátek slova' => ['nechci to', 'ne'],
    'konec slova' => ['Tak jo, ale ano', 'no'],
    'konec před písmenem s diakritikou' => ['žádné slevy', 'žádn'],
    'začátek za písmenem s diakritikou' => ['žádné slevy', 'dné'],
    'uprostřed mezi diakritikou' => ['v úterý přijedu', 'ter'],
    'konec před samostatnou diakritikou' => ["ne\u{030C}co dám", 'ne'],
    'začátek za samostatnou diakritikou' => ["ne\u{030C}co dám", 'co'],
    'část čísla' => ['dám 150 Kč', '15'],
    'žádný výskyt na hranici' => ['nechci, neberu to', 'ne'],
]);

it('jeho slova na hranici projdou a uloží se, jak je Bára poslala', function (string $message, string $said) {
    $handoff = raisedHandoff($this->scene);

    $model = TradesmanTurns::ask($this->scene, $message, [closeHandoffCall($handoff, $said), Reply::withText('Dobře.')]);

    expect(closeResults($model))->toBe([[CloseHandoffTool::closedFor(null), false]])
        ->and(readProposal($this->scene->company, $handoff)->answer['text'])->toBe(trim($said))
        ->and(readProposal($this->scene->company, $handoff)->answer['message'])->toBe($message);
})->with([
    'celé slovo před čárkou' => ['ne, tu slevu ne', 'ne'],
    'první výskyt uvnitř slova, další na hranici' => ['nechci, ne', 'ne'],
    'víc výskytů uvnitř slova, poslední na hranici' => ['nene nechci, jo ne', 'ne'],
    'diakritika na začátku, začátek zprávy' => ['žádné slevy nedám', 'žádné'],
    'diakritika na konci, konec zprávy' => ['přijedu v úterý', 'úterý'],
    'diakritika v závorce' => ['přijedu (v úterý)', 'úterý'],
    'víc mezer ve zprávě' => ['slevu   dám', 'slevu dám'],
    'víc mezer u Báry' => ['slevu dám', 'slevu   dám'],
    'zalomení řádku ve zprávě' => ["slevu\ndám", 'slevu dám'],
    'zalomení řádku u Báry' => ['slevu dám', "slevu\r\ndám"],
    'nezlomitelná mezera ve zprávě' => ["slevu\u{00A0}dám", 'slevu dám'],
    'interpunkce patří k jeho slovům' => ['Ne. Tu slevu nedám.', 'Ne.'],
    'čárka na konci a hned další slovo' => ['Ne,díky', 'Ne,'],
    'tečka na konci a hned další věta' => ['Přijedu v úterý.Zavolám', 'Přijedu v úterý.'],
    'závorka na začátku hned za slovem' => ['Přijedu(v úterý)', '(v úterý)'],
]);

it('dvě písmena jako odpověď stačí', function () {
    $handoff = raisedHandoff($this->scene);

    TradesmanTurns::ask($this->scene, 'Ne', [closeHandoffCall($handoff, 'Ne'), Reply::withText('Dobře.')]);

    expect(readProposal($this->scene->company, $handoff)->answer)->toBe(['text' => 'Ne', 'message' => 'Ne', Answer::ENTRY => TradesmanTurns::lastSaid($this->scene)]);
});

it('mezery okolo jeho slov se neověřují ani neukládají', function () {
    $handoff = raisedHandoff($this->scene);

    TradesmanTurns::ask($this->scene, 'Slevu dám.', [closeHandoffCall($handoff, "  Slevu dám.\n"), Reply::withText('Dobře.')]);

    expect(readProposal($this->scene->company, $handoff)->answer)->toBe(['text' => 'Slevu dám.', 'message' => 'Slevu dám.', Answer::ENTRY => TradesmanTurns::lastSaid($this->scene)]);
});

it('otázku jiného druhu Bára nezavře, zůstane na tlačítkách', function () {
    $question = Proposals::question($this->scene->company, Proposals::room($this->scene->company, '+420602111999'));

    expectNotClosable($this->scene, $question);
});

it('otázku s obsahem, který registr nezná, Bára nezavře', function () {
    $question = Proposals::question($this->scene->company, Proposals::room($this->scene->company, '+420602111999'));
    overwritePayload($question, ['kind' => 'gone']);

    // Přímo: tah s takovým návrhem mezi čekajícími selže dřív, než se k nástroji dostane.
    $result = closeInConversation(userAssistant($this->scene), $question);

    expect($result->rejectionCode(''))->toBe('not_closable_in_conversation')
        ->and(readProposal($this->scene->company, $question)->status)->toBe(ProposalStatus::Pending);
});

it('návrh jiného typu než otázka Bára nezavře, ani kdyby se obsahem tvářil jako předání', function () {
    Proposals::registerTestModules();
    $approval = Proposals::approval($this->scene->company, Proposals::room($this->scene->company, '+420602111999'));
    overwritePayload($approval, ['kind' => 'handoff', 'text' => 'Poslat Novákovi odpověď?', 'command' => ['type' => 'test_command', 'input' => []]]);

    expectNotClosable($this->scene, $approval);
});

it('parťák, který nejedná za uživatele, návrh nezavře', function () {
    $handoff = raisedHandoff($this->scene);

    $result = closeInConversation(Actor::assistant($this->scene->company->id), $handoff);

    expect($result->ok())->toBeFalse()
        ->and($result->rejectionCode(''))->toBe('answer_by_tradesman')
        ->and(readProposal($this->scene->company, $handoff)->status)->toBe(ProposalStatus::Pending);
});

it('samotná akce soukromé předání kolegy nezavře: je, jako by neexistovalo', function () {
    $private = conversationHandoff($this->scene, Proposals::tradesman($this->scene->company));

    expect(fn () => closeInConversation(userAssistant($this->scene), $private))->toThrow(ModelNotFoundException::class)
        ->and(readProposal($this->scene->company, $private)->status)->toBe(ProposalStatus::Pending);
});

it('samotná akce na rozhodnuté předání řekne, že je už vyřízené, a odpověď nepřepíše', function () {
    $handoff = raisedHandoff($this->scene);
    Proposals::answer($this->scene->company, $this->scene->workerId, $handoff, ['text' => 'Vyřídím sám.']);

    $result = closeInConversation(userAssistant($this->scene), $handoff);

    expect($result->rejectionCode(''))->toBe('already_decided')
        ->and(readProposal($this->scene->company, $handoff)->answer)->toBe(['text' => 'Vyřídím sám.']);
});

it('když předání během ověřování vyřídí ťuknutím, Bára se dozví, že už nečeká', function () {
    $handoff = raisedHandoff($this->scene);
    TradesmanTurns::ask($this->scene, TRADESMAN_SAID, [Reply::withText('Promyslím to.')]);
    $tapped = false;
    DB::listen(function (QueryExecuted $query) use (&$tapped, $handoff) {
        if (! $tapped && str_contains($query->sql, 'conversation_entries')) {
            $tapped = true;
            Proposals::answer($this->scene->company, $this->scene->workerId, $handoff, ['text' => 'Vyřídím sám.']);
        }
    });

    $outcome = runCloseHandoff($this->scene, $handoff, TRADESMAN_SAID);

    expect($tapped)->toBeTrue()
        ->and($outcome->text)->toBe(CloseHandoffTool::NOT_WAITING)
        ->and($outcome->isError)->toBeTrue()
        ->and(readProposal($this->scene->company, $handoff)->answer)->toBe(['text' => 'Vyřídím sám.']);
});

it('izolace firem: cizí návrh je, jako by nečekal, a nic se na něm nestane', function () {
    $other = Companies::create('Cizí instalatér');
    $foreign = Proposals::question($other, Proposals::room($other, '+420602111222'));
    BlindFake::knows($foreign, 'test chyby: návrh cizí firmy, který model nemá odkud znát; fake ho posílá schválně a nástroj ho má odmítnout');

    $model = TradesmanTurns::ask($this->scene, 'Ano.', [closeHandoffCall($foreign, 'Ano.'), Reply::withText('Dobře.')]);

    expect(closeResults($model))->toBe([[CloseHandoffTool::NOT_WAITING, true]])
        ->and(readProposal($other, $foreign)->status)->toBe(ProposalStatus::Pending);
});

it('neplatné ID nic neshodí a předání z rozhovoru kolegy je, jako by nečekalo', function () {
    $private = conversationHandoff($this->scene, Proposals::tradesman($this->scene->company));
    BlindFake::knows($private, 'test chyby: předání z rozhovoru kolegy, které model nemá odkud znát; fake ho posílá schválně a nástroj ho má odmítnout');

    $garbage = TradesmanTurns::ask($this->scene, 'Ano.', [closeHandoffCall('není-id', 'Ano.'), Reply::withText('Dobře.')]);
    $colleague = TradesmanTurns::ask($this->scene, 'Ano.', [closeHandoffCall($private, 'Ano.'), Reply::withText('Dobře.')]);

    expect(closeResults($garbage))->toBe([[CloseHandoffTool::NOT_WAITING, true]])
        ->and(closeResults($colleague))->toBe([[CloseHandoffTool::NOT_WAITING, true]])
        ->and(readProposal($this->scene->company, $private)->status)->toBe(ProposalStatus::Pending);
});

it('předání z jeho vlastního rozhovoru zavře, i když žádnou místnost nemá', function () {
    $handoff = conversationHandoff($this->scene, $this->scene->workerId);

    $model = TradesmanTurns::ask($this->scene, 'Vyřízeno.', [closeHandoffCall($handoff, 'Vyřízeno.'), Reply::withText('Dobře.')]);

    expect(readProposal($this->scene->company, $handoff)->status)->toBe(ProposalStatus::Answered)
        ->and(closeResults($model))->toBe([[CloseHandoffTool::SETTLED.' '.CustomerFollowUp::NOT_A_CUSTOMER, false]]);
});
