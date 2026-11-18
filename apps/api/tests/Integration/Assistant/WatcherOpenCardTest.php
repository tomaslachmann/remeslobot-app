<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\Modes\Watcher\Cues\Actions\RecordCue;
use App\Domain\Assistant\Modes\Watcher\Cues\CueKind;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Assistant\Tools\AskForDecision\AskForDecisionTool;
use App\Domain\Assistant\Tools\AskForDecision\OpenDecisionCards;
use App\Domain\Assistant\Tools\ConfirmOfferedTime\ConfirmOfferedTimeTool;
use App\Domain\Company\Company;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Actions\WithdrawProposal;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Subjects\Room\RoomSubject;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Proposals;
use Tests\Support\Rooms;

/*
 * Jedno rozhodnutí, jedna karta (#1181, N4 a scénář 11 ze zkoušky 18. 11.), šev 3 s fake modelem: Hlídač nad místností
 * s kartou, kterou řemeslník rozhoduje o termínu nebo předání, nepoloží druhou otázku. Výsledek nástroje kartu ukáže.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | čeká karta `appointment_request`, Hlídač zavolá `ask_for_decision` | chyba s ID karty, druhá karta nevznikne |
 * | čeká předání (`handoff`, sleva), Hlídač zavolá `ask_for_decision` | totéž |
 * | čeká jen textová otázka jiného znění | otázka projde (karta, která nerozhoduje o věci, neblokuje) |
 * | karta čeká v jiné místnosti | otázka projde |
 * | termínová karta už je vyřízená | otázka projde |
 * | rada v chybě `confirm_offered_time` | vede k `hold_appointment`, ne rovnou k `ask_tradesman` |
 */

uses(CleanDatabase::class);

afterEach(fn () => Turns::repairInserts());

beforeEach(function () {
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    Queue::fake([RunAssistantTurn::class]);
});

const OPEN_CARD_REQUEST = ['kind' => 'appointment_request', 'appointment_id' => '00000000-0000-4000-8000-000000000001', 'version' => 1];
const OPEN_CARD_HANDOFF = ['kind' => 'handoff', 'reason' => 'tool_limit', 'after_input_id' => null, 'last_input_id' => '00000000-0000-4000-8000-000000000002', 'pending_tools' => [], 'customer_notified' => false, 'topic_kind' => 'discount'];

/** Karta u řemeslníka k místnosti; vrátí její ID. @param array<string, mixed> $payload */
function openCard(Company $company, string $room, array $payload): string
{
    return Proposals::id(Proposals::send($company, new RaiseProposal('question', RoomSubject::NAME, $room, $payload, (string) Str::uuid7())));
}

/** Myslící tah Hlídače nad místností, ve kterém model zavolá `ask_for_decision`; vrátí model. */
function watcherAsks(Company $company, string $room, string $question): FakeModel
{
    CompanyActions::run($company, new RecordCue('room', $room, CueKind::Event, (string) Str::uuid7(), now()->toIso8601ZuluString('microsecond'), (string) $company->timezone->localDate(now())));
    $model = FakeModel::swap([Reply::withToolCall(AskForDecisionTool::NAME, ['question' => $question], id: 'call_ask'), ReplyTurns::silent()]);
    Turns::run($company, $room, AssistantMode::Watcher);

    return $model;
}

/** @return list<Proposal> */
function openCardsOf(Company $company): array
{
    return CompanyContext::run($company->id, fn () => Proposal::query()->orderBy('created_at')->orderBy('id')->get()->all());
}

it('čeká karta k rozhodnutí: Hlídač druhou otázku nepoloží a výsledek ukáže kartu', function (array $payload) {
    $company = Companies::create('Hájek podlahy');
    $room = ReplyTurns::room($company);
    $card = openCard($company, $room, $payload);

    $model = watcherAsks($company, $room, 'Zákazník navrhuje pondělí 10:00. Máš ten termín volný a chceš ho potvrdit?');

    [$result, $isError] = ReplyTurns::results($model)[0];
    expect($isError)->toBeTrue()
        ->and($result)->toStartWith(sprintf(OpenDecisionCards::ALREADY_DECIDING, $card, ''))
        ->and(array_map(fn (Proposal $proposal) => $proposal->id, openCardsOf($company)))->toBe([$card]);
})->with([
    'žádost o termín' => [OPEN_CARD_REQUEST],
    'předání (sleva)' => [OPEN_CARD_HANDOFF],
]);

it('čeká jen textová otázka: karta, která o věci nerozhoduje, jinou otázku neblokuje', function () {
    $company = Companies::create('Hájek podlahy');
    $room = ReplyTurns::room($company);
    openCard($company, $room, ['kind' => 'text', 'text' => 'Zaplatil Novák zálohu?']);

    $model = watcherAsks($company, $room, 'Máš pro zákazníka volný čtvrtek?');

    expect(ReplyTurns::results($model)[0][0])->toStartWith(AskForDecisionTool::ASKED)
        ->and(openCardsOf($company))->toHaveCount(2);
});

it('karta čeká v jiné místnosti: otázka k této místnosti projde', function () {
    $company = Companies::create('Hájek podlahy');
    $room = ReplyTurns::room($company);
    openCard($company, (string) Rooms::sms($company, '+420777999888', 'Dobrý den.')->roomId, OPEN_CARD_REQUEST);

    $model = watcherAsks($company, $room, 'Máš pro zákazníka volný čtvrtek?');

    expect(ReplyTurns::results($model)[0][0])->toStartWith(AskForDecisionTool::ASKED);
});

it('karta už je vyřízená: otázka projde', function () {
    $company = Companies::create('Hájek podlahy');
    $room = ReplyTurns::room($company);
    $card = openCard($company, $room, OPEN_CARD_REQUEST);
    app(Actions::class)->run(Actor::assistant($company->id), new WithdrawProposal($card), 'withdraw:'.$card);

    $model = watcherAsks($company, $room, 'Máš pro zákazníka volný čtvrtek?');

    expect(ReplyTurns::results($model)[0][0])->toStartWith(AskForDecisionTool::ASKED);
});

it('chyba confirm_offered_time radí podržet termín, na stejný čas se přes ask_tradesman neptá', function () {
    expect(ConfirmOfferedTimeTool::NOT_OFFERED)->toContain('hold_appointment')
        ->and(ConfirmOfferedTimeTool::NOT_OFFERED)->toContain('neptej');
});
