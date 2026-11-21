<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\Modes\Watcher\Cues\Actions\RecordCue;
use App\Domain\Assistant\Modes\Watcher\Cues\CueKind;
use App\Domain\Assistant\Modes\Watcher\Decisions\AssistantDecision;
use App\Domain\Assistant\Modes\Watcher\Decisions\DecisionKind;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Assistant\Tools\WithdrawProposal\ProposalWithdrawal;
use App\Domain\Assistant\Tools\WithdrawProposal\Watcher\WithdrawOwnProposalTool;
use App\Domain\Company\Company;
use App\Domain\Conversation\ConversationEntry;
use App\Domain\Conversation\Kinds\TextAssistant\TextAssistantKind;
use App\Domain\Proposals\ProposalStatus;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\UserContext;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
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
 * | karta z myšlení, fake model ji stáhne s větou | karta stažená, věta v Rozhovoru vlastníka, tah zapíše `acted` s kartou |
 * | karta z rozhovoru s řemeslníkem, od zákazníka, nebo z neznámého tahu | `NOT_YOURS`, karta čeká, žádná věta |
 * | karta myšlení jiné firmy | `NOT_FOUND`, cizí karta čeká, žádná věta |
 * | prázdná věta | chyba nástroje, karta čeká |
 * | karta už stažená | `ALREADY_WITHDRAWN`, druhá věta nevznikne |
 * | tah po stažení spadne a obnoví se | karta stažená, jedna věta, jedno `acted` |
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

/** Karta (otázka) z tahu v režimu `$mode` nad subjektem `$subjectId`; vrátí ID karty. */
function ownCardFrom(Company $company, string $room, AssistantMode $mode, string $subjectId, string $subjectType = 'room'): string
{
    $turn = Turns::finished($company, $mode, $subjectId, $subjectType);

    return Proposals::id(Proposals::send($company, Proposals::make('question', ['kind' => 'text', 'text' => 'Mám Dvořákové připomenout nabídku?', 'options' => ['ano', 'ne']], $room, turnId: $turn)));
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

it('kartu, kterou založil v myšlení, Hlídač stáhne: už nečeká, věta zůstane v Rozhovoru a tah zapíše acted', function () {
    $company = Companies::create('Hájek podlahy');
    $owner = Proposals::tradesman($company);
    $room = ReplyTurns::room($company);
    $card = ownCardFrom($company, $room, AssistantMode::Watcher, $room);

    $model = ownCardThinks($company, $room, [ownCardWithdraw($card), Reply::withText('Hotovo.')]);

    [$decision] = ownCardDecisions($company);
    expect(ReplyTurns::results($model))->toHaveCount(1)
        ->and(ReplyTurns::results($model)[0][0])->toStartWith(WithdrawOwnProposalTool::WITHDRAWN)
        ->and(ReplyTurns::results($model)[0][1])->toBeFalse()
        ->and(Proposals::load($company, $card)->status)->toBe(ProposalStatus::Withdrawn)
        ->and(ownCardNotes($company, $owner))->toBe([OWN_CARD_NOTE])
        ->and(ownCardDecisions($company))->toHaveCount(1)
        ->and($decision->kind)->toBe(DecisionKind::Acted)
        ->and($decision->proposal_id)->toBe($card)
        ->and(RecordingOutbound::$sent)->toBe([])
        ->and(Turns::outbound($company, $room))->toBe([]);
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

it('kartu z tahu, který tu není, nestáhne', function () {
    $company = Companies::create('Hájek podlahy');
    $owner = Proposals::tradesman($company);
    $room = ReplyTurns::room($company);
    $card = Proposals::id(Proposals::send($company, Proposals::make('question', ['kind' => 'text', 'text' => 'Mám Dvořákové připomenout nabídku?', 'options' => ['ano', 'ne']], $room)));

    $model = ownCardThinks($company, $room, [ownCardWithdraw($card), ReplyTurns::silent()]);

    expect(ReplyTurns::results($model)[0][0])->toStartWith(WithdrawOwnProposalTool::NOT_YOURS)
        ->and(Proposals::load($company, $card)->status)->toBe(ProposalStatus::Pending)
        ->and(ownCardNotes($company, $owner))->toBe([]);
});

it('kartu myšlení jiné firmy nevidí: nic nestáhne a cizí karta dál čeká (izolace firem)', function () {
    [$ours, $theirs] = Companies::two();
    $owner = Proposals::tradesman($ours);
    $room = ReplyTurns::room($ours);
    $theirRoom = ReplyTurns::room($theirs);
    $foreign = ownCardFrom($theirs, $theirRoom, AssistantMode::Watcher, $theirRoom);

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
        ->and(ReplyTurns::results($model)[0][0])->toStartWith(WithdrawOwnProposalTool::WITHDRAWN)
        ->and(ReplyTurns::results($model)[0][1])->toBeFalse()
        ->and(ownCardNotes($company, $owner))->toBe([OWN_CARD_NOTE])
        ->and(ownCardDecisions($company))->toHaveCount(1)
        ->and($decision->kind)->toBe(DecisionKind::Acted)
        ->and($decision->proposal_id)->toBe($card);
});
