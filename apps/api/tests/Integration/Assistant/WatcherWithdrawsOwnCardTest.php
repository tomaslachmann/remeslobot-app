<?php

use App\Domain\Actions\Actor;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Appointments\Templates\AppointmentTime;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Modes\Watcher\Conversation\TradesmanNote;
use App\Domain\Assistant\Modes\Watcher\Cues\Actions\RecordCue;
use App\Domain\Assistant\Modes\Watcher\Cues\CueKind;
use App\Domain\Assistant\Modes\Watcher\Decisions\Actions\RecordDecision;
use App\Domain\Assistant\Modes\Watcher\Decisions\AssistantDecision;
use App\Domain\Assistant\Modes\Watcher\Decisions\DecisionKind;
use App\Domain\Assistant\Modes\Watcher\Decisions\TurnConclusion;
use App\Domain\Assistant\Outcome\ToolCards;
use App\Domain\Assistant\Outcome\ToolHandover;
use App\Domain\Assistant\Outcome\ToolNotice;
use App\Domain\Assistant\Outcome\ToolTemplate;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\WithdrawProposal\ProposalWithdrawal;
use App\Domain\Assistant\Tools\WithdrawProposal\Watcher\WithdrawOwnProposalTool;
use App\Domain\Company\Company;
use App\Domain\Conversation\Blocks\Block;
use App\Domain\Conversation\ConversationEntry;
use App\Domain\Conversation\Kinds\TextAssistant\TextAssistantKind;
use App\Domain\Drawer\Records\RecordAddress;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Informing\About;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\TurnKey;
use App\Domain\Rooms\Outbound\CheckedReply;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\UserContext;
use App\Support\Time\Timezone;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\Dossiers;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Proposals;
use Tests\Support\Rooms\RecordingOutbound;

/*
 * Hlídač stáhne svou kartu (#1171 část 2/2), šev 3 s fake modelem nad podnětem místnosti. Zakladatel 18. 11. 2026:
 * „Jen karty, které sám založil (Recommended)“ a „Ano, krátká věta (Recommended)“; orchestrátor: tah, který jen
 * stáhl svou kartu, zapíše `acted`.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | složka myšlení s kartami z myšlení, z rozhovoru, od zákazníka, bez tahu a z tahu, který tu není | `yours: true` jen u karty z myšlení |
 * | karta z myšlení, fake model ji stáhne s větou; firma má i člena | karta stažená, věta jen v Rozhovoru vlastníka, tah zapíše `acted` s kartou |
 * | dvě vlastní karty v jednom tahu, druhá věta s mezerami na okrajích | obě stažené, dvě věty, druhá oříznutá |
 * | totéž ve firmě bez aktivního vlastníka | karta stažená, model se dozví, že větu nikdo neuvidí |
 * | karta z rozhovoru s řemeslníkem, od zákazníka, bez tahu nebo z tahu, který tu není | `NOT_YOURS`, karta čeká, žádná věta |
 * | karta myšlení jiné firmy | `NOT_FOUND`, cizí karta čeká, žádná věta |
 * | prázdná věta | chyba nástroje, karta čeká |
 * | karta už stažená | `ALREADY_WITHDRAWN`, druhá věta nevznikne |
 * | tah po stažení spadne a obnoví se | karta stažená, jedna věta, jedno `acted` |
 * | tah začal před půlnocí a končí po ní | rozhodnutí nese den začátku tahu |
 * | tah, který už rozhodl nástrojem (i po stažení karty) | jedno rozhodnutí a jediný pokus o něj, konec tahu nezkouší `acted` ani zálohu |
 * | kopie výsledku (`reached`, `touching`, `saying`) | věta i ostatní pole zůstanou |
 *
 * „Teď“ je pondělí 9. 11. 2026 10:00.
 */

uses(CleanDatabase::class);

afterEach(fn () => Turns::repairInserts());

beforeEach(function () {
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    Queue::fake([RunAssistantTurn::class]);
    RecordingOutbound::reset();
});

const OWN_CARD_NOTE = 'Vzala jsem zpět otázku k Dvořákové, nabídku přijala.';

const OWN_CARD_QUESTION = ['kind' => 'text', 'text' => 'Mám Dvořákové připomenout nabídku?', 'options' => ['ano', 'ne']];

/** Karta (otázka) z tahu v režimu `$mode` nad subjektem `$subjectId`; vrátí ID karty. */
function ownCardFrom(Company $company, string $room, AssistantMode $mode, string $subjectId, string $subjectType = 'room'): string
{
    $turn = Turns::finished($company, $mode, $subjectId, $subjectType);

    return Proposals::id(Proposals::send($company, Proposals::make('question', OWN_CARD_QUESTION, $room, turnId: $turn)));
}

/** Karta s tahem `$turnId`, který v databázi není, nebo úplně bez tahu (`null`). */
function ownCardWithoutTurn(Company $company, string $room, ?string $turnId): string
{
    return Proposals::id(Proposals::send($company, new RaiseProposal('question', 'room', $room, OWN_CARD_QUESTION, TurnKey::call((string) Str::uuid7(), 1, 0), turnId: $turnId, about: About::card())));
}

/** Myšlení nad místností s podnětem `event`; vrátí model tahu. @param list<Reply|\Closure(Prompt): Reply> $replies */
function ownCardThinks(Company $company, string $room, array $replies): FakeModel
{
    CompanyActions::run($company, new RecordCue('room', $room, CueKind::Event, (string) Str::uuid7(), now()->toIso8601ZuluString('microsecond'), (string) $company->timezone->localDate(now())));
    $model = FakeModel::swap($replies);
    Turns::run($company, $room, AssistantMode::Watcher);

    return $model;
}

function ownCardWithdraw(string $card, string $note = OWN_CARD_NOTE, string $id = 'call_withdraw'): Reply
{
    return Reply::withToolCall(WithdrawOwnProposalTool::NAME, ['proposal_id' => $card, 'note' => $note], id: $id);
}

/** @return list<string> věty parťáka v Rozhovoru člena `$userId` */
function ownCardNotes(Company $company, string $userId): array
{
    return UserContext::run($userId, fn () => CompanyContext::run($company->id, fn () => ConversationEntry::query()
        ->where('kind', TextAssistantKind::NAME)->orderBy('seq')->get()->map(fn (ConversationEntry $entry) => $entry->body['text'])->all()));
}

/** @return list<AssistantDecision> */
function ownCardDecisions(Company $company): array
{
    return CompanyContext::run($company->id, fn () => AssistantDecision::query()->get()->all());
}

it('ve složce myšlení má pole yours jen karta, kterou Hlídač založil v myšlení', function () {
    $company = Companies::create('Hájek podlahy');
    $owner = Proposals::tradesman($company);
    $room = ReplyTurns::room($company);
    $mine = ownCardFrom($company, $room, AssistantMode::Watcher, $room);
    $fromConversation = ownCardFrom($company, $room, AssistantMode::Tradesman, $owner, 'conversation');
    $fromCustomer = ownCardFrom($company, $room, AssistantMode::Customer, $room);
    $withoutTurn = ownCardWithoutTurn($company, $room, null);
    $vanished = ownCardWithoutTurn($company, $room, (string) Str::uuid7());

    $waiting = Dossiers::of($company, 'room', $room)['open_items']['waiting_for_tradesman'];

    expect(array_column($waiting, 'yours', 'id'))->toEqual([$mine => true, $fromConversation => false, $fromCustomer => false, $withoutTurn => false, $vanished => false]);
});

it('kartu, kterou založil v myšlení, Hlídač stáhne: už nečeká, věta zůstane jen v Rozhovoru vlastníka a tah zapíše acted', function () {
    $company = Companies::create('Hájek podlahy');
    $owner = Proposals::tradesman($company);
    $member = Companies::user();
    Companies::addMember($company, $member, 'member');
    $room = ReplyTurns::room($company);
    $card = ownCardFrom($company, $room, AssistantMode::Watcher, $room);

    $model = ownCardThinks($company, $room, [ownCardWithdraw($card), Reply::withText('Hotovo.')]);

    [$decision] = ownCardDecisions($company);
    expect(ReplyTurns::results($model))->toHaveCount(1)
        ->and(ReplyTurns::results($model)[0][0])->toStartWith(WithdrawOwnProposalTool::WITHDRAWN.' '.TradesmanNote::LEFT)
        ->and(ReplyTurns::results($model)[0][1])->toBeFalse()
        ->and(Proposals::load($company, $card)->status)->toBe(ProposalStatus::Withdrawn)
        ->and(ownCardNotes($company, $owner))->toBe([OWN_CARD_NOTE])
        ->and(ownCardNotes($company, $member->id))->toBe([])
        ->and(ownCardDecisions($company))->toHaveCount(1)
        ->and($decision->kind)->toBe(DecisionKind::Acted)
        ->and($decision->proposal_id)->toBe($card)
        ->and(RecordingOutbound::$sent)->toBe([])
        ->and(Turns::outbound($company, $room))->toBe([]);
});

it('dvě vlastní karty v jednom tahu: obě stažené, každá má svou větu a věta je bez mezer na okrajích', function () {
    $company = Companies::create('Hájek podlahy');
    $owner = Proposals::tradesman($company);
    $room = ReplyTurns::room($company);
    $card = ownCardFrom($company, $room, AssistantMode::Watcher, $room);
    $other = ownCardFrom($company, $room, AssistantMode::Watcher, $room);
    $second = 'Beru zpět i druhou otázku, už je vyřízená.';

    $model = ownCardThinks($company, $room, [ownCardWithdraw($card), ownCardWithdraw($other, "  {$second}\n", 'call_other'), Reply::withText('Hotovo.')]);

    expect(array_column(ReplyTurns::results($model), 1))->toBe([false, false])
        ->and(Proposals::load($company, $other)->status)->toBe(ProposalStatus::Withdrawn)
        ->and(ownCardNotes($company, $owner))->toBe([OWN_CARD_NOTE, $second])
        ->and(ownCardDecisions($company)[0]->proposal_id ?? null)->toBe($card);
});

it('ve firmě bez aktivního vlastníka kartu stáhne a po pravdě řekne, že větu nikdo neuvidí', function () {
    $company = Companies::create('Hájek podlahy');
    $room = ReplyTurns::room($company);
    $card = ownCardFrom($company, $room, AssistantMode::Watcher, $room);

    $model = ownCardThinks($company, $room, [ownCardWithdraw($card), Reply::withText('Hotovo.')]);

    expect(ReplyTurns::results($model)[0][0])->toStartWith(WithdrawOwnProposalTool::WITHDRAWN.' '.TradesmanNote::NOBODY)
        ->and(ReplyTurns::results($model)[0][1])->toBeFalse()
        ->and(Proposals::load($company, $card)->status)->toBe(ProposalStatus::Withdrawn);
});

it('kartu z rozhovoru s řemeslníkem ani od zákazníka nestáhne: karta čeká a věta nevznikne', function (AssistantMode $mode, bool $ownerConversation) {
    $company = Companies::create('Hájek podlahy');
    $owner = Proposals::tradesman($company);
    $room = ReplyTurns::room($company);
    $card = $ownerConversation ? ownCardFrom($company, $room, $mode, $owner, 'conversation') : ownCardFrom($company, $room, $mode, $room);

    $model = ownCardThinks($company, $room, [ownCardWithdraw($card), ReplyTurns::silent()]);

    [$decision] = ownCardDecisions($company);
    expect(ReplyTurns::results($model)[0][0])->toStartWith(WithdrawOwnProposalTool::NOT_YOURS)
        ->and(ReplyTurns::results($model)[0][1])->toBeTrue()
        ->and(Proposals::load($company, $card)->status)->toBe(ProposalStatus::Pending)
        ->and(ownCardNotes($company, $owner))->toBe([])
        ->and($decision->kind)->toBe(DecisionKind::Silent);
})->with([
    'z rozhovoru s řemeslníkem' => [AssistantMode::Tradesman, true],
    'od zákazníka' => [AssistantMode::Customer, false],
]);

it('kartu bez tahu ani z tahu, který tu není (retence), nestáhne', function (bool $withTurn) {
    $company = Companies::create('Hájek podlahy');
    $owner = Proposals::tradesman($company);
    $room = ReplyTurns::room($company);
    $card = ownCardWithoutTurn($company, $room, $withTurn ? (string) Str::uuid7() : null);

    $model = ownCardThinks($company, $room, [ownCardWithdraw($card), ReplyTurns::silent()]);

    expect(ReplyTurns::results($model)[0][0])->toStartWith(WithdrawOwnProposalTool::NOT_YOURS)
        ->and(Proposals::load($company, $card)->status)->toBe(ProposalStatus::Pending)
        ->and(ownCardNotes($company, $owner))->toBe([]);
})->with(['bez tahu' => false, 'tah, který tu není' => true]);

it('kartu myšlení jiné firmy nevidí: nic nestáhne a cizí karta dál čeká (izolace firem)', function () {
    [$ours, $theirs] = Companies::two();
    $owner = Proposals::tradesman($ours);
    $room = ReplyTurns::room($ours);
    $theirRoom = ReplyTurns::room($theirs);
    $foreign = ownCardFrom($theirs, $theirRoom, AssistantMode::Watcher, $theirRoom);
    BlindFake::knows($foreign, 'test chyby: karta jiné firmy, kterou model nemá odkud znát; fake ji posílá schválně a nástroj má říct, že tu není');

    $model = ownCardThinks($ours, $room, [ownCardWithdraw($foreign), ReplyTurns::silent()]);

    expect(ReplyTurns::results($model)[0][0])->toStartWith(ProposalWithdrawal::NOT_FOUND)
        ->and(ReplyTurns::results($model)[0][1])->toBeTrue()
        ->and(Proposals::load($theirs, $foreign)->status)->toBe(ProposalStatus::Pending)
        ->and(ownCardNotes($ours, $owner))->toBe([]);
});

it('bez věty pro řemeslníka kartu nestáhne', function () {
    $company = Companies::create('Hájek podlahy');
    $owner = Proposals::tradesman($company);
    $room = ReplyTurns::room($company);
    $card = ownCardFrom($company, $room, AssistantMode::Watcher, $room);

    $model = ownCardThinks($company, $room, [ownCardWithdraw($card, '   '), ReplyTurns::silent()]);

    expect(ReplyTurns::results($model)[0][0])->toStartWith(WithdrawOwnProposalTool::EMPTY_NOTE)
        ->and(ReplyTurns::results($model)[0][1])->toBeTrue()
        ->and(Proposals::load($company, $card)->status)->toBe(ProposalStatus::Pending)
        ->and(ownCardNotes($company, $owner))->toBe([]);
});

it('už staženou kartu podruhé nestáhne a druhá věta nevznikne', function () {
    $company = Companies::create('Hájek podlahy');
    $owner = Proposals::tradesman($company);
    $room = ReplyTurns::room($company);
    $card = ownCardFrom($company, $room, AssistantMode::Watcher, $room);

    ownCardThinks($company, $room, [ownCardWithdraw($card), Reply::withText('Hotovo.')]);
    BlindFake::knows($card, 'zastaralé id: kartu stáhl dřívější tah a staženou Bárou složka myšlení neukazuje; test hlídá, že opakované stažení skončí ALREADY_WITHDRAWN');
    $again = ownCardThinks($company, $room, [ownCardWithdraw($card, 'Tu otázku k Dvořákové beru zpátky.', 'call_again'), ReplyTurns::silent()]);

    expect(ReplyTurns::results($again)[0][0])->toStartWith(ProposalWithdrawal::ALREADY_WITHDRAWN)
        ->and(ReplyTurns::results($again)[0][1])->toBeTrue()
        ->and(ownCardNotes($company, $owner))->toBe([OWN_CARD_NOTE]);
});

it('tah spadne po stažení a obnoví se: karta stažená, jedna věta a jedno acted (klíč volání se použije znovu)', function () {
    $company = Companies::create('Hájek podlahy');
    $owner = Proposals::tradesman($company);
    $room = ReplyTurns::room($company);
    $card = ownCardFrom($company, $room, AssistantMode::Watcher, $room);
    CompanyActions::run($company, new RecordCue('room', $room, CueKind::Event, (string) Str::uuid7(), now()->toIso8601ZuluString('microsecond'), (string) $company->timezone->localDate(now())));
    $model = FakeModel::swap([
        ownCardWithdraw($card),
        fn () => throw new RuntimeException('Worker spadl po nástroji.'),
        Reply::withText('Hotovo.'),
    ]);

    expect(fn () => Turns::run($company, $room, AssistantMode::Watcher))->toThrow(RuntimeException::class);
    expect(ownCardNotes($company, $owner))->toBe([OWN_CARD_NOTE]);
    Turns::run($company, $room, AssistantMode::Watcher);

    [$decision] = ownCardDecisions($company);
    expect(Proposals::load($company, $card)->status)->toBe(ProposalStatus::Withdrawn)
        ->and(ReplyTurns::results($model)[0][0])->toStartWith(WithdrawOwnProposalTool::WITHDRAWN.' '.TradesmanNote::LEFT)
        ->and(ReplyTurns::results($model)[0][1])->toBeFalse()
        ->and(ownCardNotes($company, $owner))->toBe([OWN_CARD_NOTE])
        ->and(ownCardDecisions($company))->toHaveCount(1)
        ->and($decision->kind)->toBe(DecisionKind::Acted)
        ->and($decision->proposal_id)->toBe($card);
});

it('tah začal před půlnocí a končí po ní: rozhodnutí nese den, kdy tah začal', function () {
    $company = Companies::create('Hájek podlahy');
    $room = ReplyTurns::room($company);
    $id = Turns::finished($company, AssistantMode::Watcher, $room);
    $turn = new AssistantTurn($id, $company->id, AssistantMode::Watcher, 'room', $room, null, (string) Str::uuid7(), 'test-1', Appointments::at('2026-11-09 23:59'));
    $this->travelTo(Appointments::at('2026-11-10 00:01'));

    app(TurnConclusion::class)->afterFallback($turn, Actor::assistant($company->id));

    expect(ownCardDecisions($company))->toHaveCount(1)
        ->and((string) ownCardDecisions($company)[0]->local_date)->toStartWith('2026-11-09');
});

it('tah, který už rozhodl nástrojem: konec tahu druhé rozhodnutí nezkouší, ani acted, ani mlčení zálohy', function (bool $withdraws) {
    $company = Companies::create('Hájek podlahy');
    Proposals::tradesman($company);
    $room = ReplyTurns::room($company);
    $card = ownCardFrom($company, $room, AssistantMode::Watcher, $room);

    ownCardThinks($company, $room, [...($withdraws ? [ownCardWithdraw($card)] : []), ReplyTurns::silent()]);

    // Druhé rozhodnutí by tabulka nepřijala (jedno na tah), pokus o něj ale zůstane v deníku akcí: bez kontroly by konec
    // tahu zkoušel `acted` (po stažení) nebo zálohu s mlčením `no_decision` (bez něj).
    $attempts = CompanyContext::run($company->id, fn () => DB::table('action_invocations')->where('command_type', RecordDecision::class)->count());
    expect(array_map(fn (AssistantDecision $decision) => $decision->kind, ownCardDecisions($company)))->toBe([DecisionKind::Silent])
        ->and($attempts)->toBe(1);
})->with(['jen mlčení' => false, 'stažení a mlčení' => true]);

it('kopie výsledku stažení drží větu i všechna ostatní pole, mění jen to, co má', function () {
    $outcome = (new ToolOutcome(
        WithdrawOwnProposalTool::WITHDRAWN,
        actionInvocationId: 'invocation',
        proposalId: 'card',
        endsTurn: true,
        notice: new ToolNotice('oznámení'),
        handover: new ToolHandover(
            block: new Block('day', ['date' => '2026-11-09']),
            conversationNote: OWN_CARD_NOTE,
            reply: new CheckedReply('Odpověď.'),
            template: new ToolTemplate('šablona', [AppointmentTime::in(Timezone::fromStored('Europe/Prague'), CarbonImmutable::parse('2026-11-10 09:00'))], 'klíč'),
        ),
        cards: new ToolCards(pendingQuestion: 'otázka'),
        reachedTradesman: 'reached',
    ))->touching(RecordAddress::parse('jobs/'.Str::uuid7()));
    $address = RecordAddress::parse('people/'.Str::uuid7());
    $copies = ['reachedTradesman' => $outcome->reached('jiné'), 'memory' => $outcome->touching($address), 'text' => $outcome->saying('Jiný text.')];

    foreach ($copies as $changed => $copy) {
        expect(array_diff_key(get_object_vars($copy), [$changed => true]))->toEqual(array_diff_key(get_object_vars($outcome), [$changed => true]));
    }
    expect($copies['memory']->memory->touched)->toEqual([$address])->and($copies['text']->handover->conversationNote)->toBe(OWN_CARD_NOTE);
});
