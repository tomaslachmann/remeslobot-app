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
use App\Domain\Assistant\Tools\AskTradesman\AskTradesmanTool;
use App\Domain\Assistant\Tools\ConfirmOfferedTime\ConfirmOfferedTimeTool;
use App\Domain\Assistant\Tools\TextQuestion\OneCardPerTopic;
use App\Domain\Company\Company;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Actions\WithdrawProposal;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\Subjects\Room\RoomSubject;
use App\Domain\Proposals\Types\Question\Contents\Handoff\HandoffContent;
use App\Domain\Proposals\Types\Question\DecisionTopic;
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
 * Jedno rozhodnutí, jedna karta (#1181, návrh #1196; N4 a scénář 11 ze zkoušky 18. 11.), šev 3 s fake modelem:
 * k jednomu tématu rozhodnutí čeká u místnosti nejvýš jedna karta, v tahu Hlídače i v tahu zákazníka.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | čeká karta termínu (`appointment_request`), Hlídač se ptá s tématem `work_date` | nic nevznikne, výsledek ukáže ID karty |
 * | čeká předání slevy (`handoff`, `discount`), Hlídač se ptá s tématem `discount` | totéž |
 * | čeká karta termínu, Hlídač se ptá na slevu | otázka projde (jiné téma) |
 * | čeká karta termínu, otázka bez tématu nebo s `other` | otázka projde (žádný klíč) |
 * | čekají dvě otázky `other`, další `other` | projde („jiné“ není jedno rozhodnutí, #399) |
 * | karta termínu v jiné místnosti, nebo už stažená | otázka projde |
 * | tah zákazníka: karta termínu čeká, `ask_tradesman` s `work_date` | nic nevznikne ani předání, rada k `replaces` |
 * | tah zákazníka: otázka slevy čeká, nová informace přes `replaces` | karta se nahradí, čeká zase jedna |
 * | tah zákazníka: sleva a termín v jednom tahu | dvě karty, každá se svým tématem |
 * | téma mimo výčet | otázka nevznikne |
 * | rada v chybě `confirm_offered_time` | vede k `hold_appointment`, ne rovnou k `ask_tradesman` |
 */

uses(CleanDatabase::class);

afterEach(fn () => Turns::repairInserts());

beforeEach(function () {
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    Queue::fake([RunAssistantTurn::class]);
});

const TOPIC_CARD_REQUEST = ['kind' => 'appointment_request', 'appointment_id' => '00000000-0000-4000-8000-000000000001', 'version' => 1];
const TOPIC_CARD_HANDOFF = ['kind' => 'handoff', 'reason' => 'tool_limit', 'after_input_id' => null, 'last_input_id' => '00000000-0000-4000-8000-000000000002', 'pending_tools' => [], 'customer_notified' => false, 'topic_kind' => 'discount'];
const TOPIC_TIME_QUESTION = 'Zákazník navrhuje pondělí 10:00. Máš ten termín volný a chceš ho potvrdit?';

/** Karta u řemeslníka k místnosti; vrátí její ID. @param array<string, mixed> $payload */
function topicCard(Company $company, string $room, array $payload): string
{
    return Proposals::id(Proposals::send($company, new RaiseProposal('question', RoomSubject::NAME, $room, $payload, (string) Str::uuid7())));
}

/**
 * Myslící tah Hlídače nad místností, ve kterém model zavolá `ask_for_decision` s `$input`; vrátí model.
 *
 * @param  array<string, mixed>  $input
 */
function watcherAsksWith(Company $company, string $room, array $input): FakeModel
{
    CompanyActions::run($company, new RecordCue('room', $room, CueKind::Event, (string) Str::uuid7(), now()->toIso8601ZuluString('microsecond'), (string) $company->timezone->localDate(now())));
    $model = FakeModel::swap([Reply::withToolCall(AskForDecisionTool::NAME, $input, id: 'call_ask'), ReplyTurns::silent()]);
    Turns::run($company, $room, AssistantMode::Watcher);

    return $model;
}

/**
 * Tah zákazníka nad místností, ve kterém model volá nástroje `$calls` (jméno a vstup) a pak odpoví; vrátí model.
 *
 * @param  list<array{string, array<string, mixed>}>  $calls
 */
function customerAsks(Company $company, string $room, array $calls): FakeModel
{
    $replies = array_map(fn (array $call, int $i) => Reply::withToolCall($call[0], $call[1], id: "call_{$i}"), $calls, array_keys($calls));
    $model = FakeModel::swap([...$replies, Reply::withText('Zeptám se.'), ReplyTurns::forcedFails()]);
    Turns::run($company, $room);

    return $model;
}

/** @return list<Proposal> */
function topicCardsOf(Company $company, ?ProposalStatus $status = null): array
{
    return CompanyContext::run($company->id, fn () => Proposal::query()->when($status !== null, fn ($query) => $query->where('status', $status))
        ->orderBy('created_at')->orderBy('id')->get()->all());
}

it('k tématu čeká karta: Hlídač druhou nezaloží a výsledek ukáže ID karty', function (array $payload, string $topic) {
    $company = Companies::create('Hájek podlahy');
    $room = ReplyTurns::room($company);
    $card = topicCard($company, $room, $payload);

    $model = watcherAsksWith($company, $room, ['question' => TOPIC_TIME_QUESTION, 'topic_kind' => $topic]);

    [$result, $isError] = ReplyTurns::results($model)[0];
    expect($isError)->toBeFalse()
        ->and($result)->toStartWith(sprintf(OneCardPerTopic::ALREADY_DECIDING, $card, ''))
        ->and($result)->not->toContain(OneCardPerTopic::REPLACES_HINT)
        ->and(array_map(fn (Proposal $proposal) => $proposal->id, topicCardsOf($company)))->toBe([$card]);
})->with([
    'termín' => [TOPIC_CARD_REQUEST, DecisionTopic::WORK_DATE],
    'předání slevy' => [TOPIC_CARD_HANDOFF, DecisionTopic::DISCOUNT],
]);

it('jiné téma, otázka bez tématu nebo s other: otázka vedle karty termínu projde', function (array $topic) {
    $company = Companies::create('Hájek podlahy');
    $room = ReplyTurns::room($company);
    topicCard($company, $room, TOPIC_CARD_REQUEST);

    $model = watcherAsksWith($company, $room, ['question' => 'Dáš zákazníkovi slevu 10 %?', ...$topic]);

    expect(ReplyTurns::results($model)[0][0])->toStartWith(AskForDecisionTool::ASKED)
        ->and(topicCardsOf($company))->toHaveCount(2)
        ->and(topicCardsOf($company)[1]->payload)->toBe(['kind' => 'text', 'text' => 'Dáš zákazníkovi slevu 10 %?', ...$topic]);
})->with([
    'sleva' => [['topic_kind' => DecisionTopic::DISCOUNT]],
    'bez tématu' => [[]],
    'jiné' => [['topic_kind' => DecisionTopic::OTHER]],
]);

it('jiné není jedno rozhodnutí: další otázka other vedle dvou čekajících projde', function () {
    $company = Companies::create('Hájek podlahy');
    $room = ReplyTurns::room($company);
    topicCard($company, $room, ['kind' => 'text', 'text' => 'Odvezeš starý kotel?', 'topic_kind' => 'other']);
    topicCard($company, $room, ['kind' => 'text', 'text' => 'Můžu platit kartou?', 'topic_kind' => 'other']);

    $model = watcherAsksWith($company, $room, ['question' => 'Vezmeš i opravu kohoutku?', 'topic_kind' => DecisionTopic::OTHER]);

    expect(ReplyTurns::results($model)[0][0])->toStartWith(AskForDecisionTool::ASKED)
        ->and(topicCardsOf($company))->toHaveCount(3);
});

it('karta termínu v jiné místnosti nebo už stažená: otázka na termín projde', function (bool $elsewhere) {
    $company = Companies::create('Hájek podlahy');
    $room = ReplyTurns::room($company);
    $card = topicCard($company, $elsewhere ? (string) Rooms::sms($company, '+420777999888', 'Dobrý den.')->roomId : $room, TOPIC_CARD_REQUEST);
    if (! $elsewhere) {
        app(Actions::class)->run(Actor::assistant($company->id), new WithdrawProposal($card), 'withdraw:'.$card);
    }

    $model = watcherAsksWith($company, $room, ['question' => TOPIC_TIME_QUESTION, 'topic_kind' => DecisionTopic::WORK_DATE]);

    expect(ReplyTurns::results($model)[0][0])->toStartWith(AskForDecisionTool::ASKED);
})->with(['jiná místnost' => [true], 'stažená' => [false]]);

it('tah zákazníka: k termínu čeká karta, ask_tradesman nic nezaloží, předání nevznikne a model dostane radu k replaces', function () {
    $company = Companies::create('Hájek podlahy');
    $room = ReplyTurns::room($company);
    $card = topicCard($company, $room, TOPIC_CARD_REQUEST);

    $model = customerAsks($company, $room, [[AskTradesmanTool::NAME, ['question' => TOPIC_TIME_QUESTION, 'topic_kind' => DecisionTopic::WORK_DATE]]]);

    [$result, $isError] = ReplyTurns::results($model)[0];
    expect($isError)->toBeFalse()
        ->and($result)->toStartWith(sprintf(OneCardPerTopic::ALREADY_DECIDING, $card, '').OneCardPerTopic::REPLACES_HINT)
        ->and(array_map(fn (Proposal $proposal) => $proposal->id, topicCardsOf($company)))->toBe([$card]);
});

it('tah zákazníka: s novou informací otázku slevy nahradí přes replaces, čeká zase jedna', function () {
    $company = Companies::create('Hájek podlahy');
    $room = ReplyTurns::room($company);
    customerAsks($company, $room, [[AskTradesmanTool::NAME, ['question' => 'Zákazník chce slevu. Dáš mu ji?', 'topic_kind' => DecisionTopic::DISCOUNT]]]);
    $first = topicCardsOf($company)[0]->id;
    Rooms::sms($company, '+420777123456', 'A objednám i schody, když dáte 10 %.');

    $model = customerAsks($company, $room, [
        [AskTradesmanTool::NAME, ['question' => 'Zákazník chce slevu 10 %, objedná i schody. Dáš mu ji?', 'topic_kind' => DecisionTopic::DISCOUNT]],
        [AskTradesmanTool::NAME, ['question' => 'Zákazník chce slevu 10 %, objedná i schody. Dáš mu ji?', 'topic_kind' => DecisionTopic::DISCOUNT, 'replaces' => $first]],
    ]);

    $results = ReplyTurns::results($model);
    $pending = topicCardsOf($company, ProposalStatus::Pending);
    expect($results[0][0])->toStartWith(sprintf(OneCardPerTopic::ALREADY_DECIDING, $first, ': Zákazník chce slevu. Dáš mu ji?'))
        ->and($results[1][1])->toBeFalse()
        ->and($results[1][0])->toStartWith(AskTradesmanTool::ASKED)
        ->and($pending)->toHaveCount(1)
        ->and($pending[0]->id)->not->toBe($first)
        ->and($pending[0]->payload['topic_kind'])->toBe('discount');
});

it('tah zákazníka: sleva a termín jsou dvě rozhodnutí, vzniknou dvě karty', function () {
    $company = Companies::create('Hájek podlahy');
    $room = ReplyTurns::room($company);

    $model = customerAsks($company, $room, [
        [AskTradesmanTool::NAME, ['question' => 'Dáš zákazníkovi slevu 10 %?', 'topic_kind' => DecisionTopic::DISCOUNT]],
        [AskTradesmanTool::NAME, ['question' => 'Zákazník by chtěl práci až v prosinci. Jde to?', 'topic_kind' => DecisionTopic::WORK_DATE]],
    ]);

    expect(array_map(fn (array $result) => $result[1], ReplyTurns::results($model)))->toBe([false, false])
        ->and(array_map(fn (Proposal $proposal) => $proposal->payload['topic_kind'] ?? null, topicCardsOf($company)))->toBe(['discount', 'work_date']);
});

it('téma mimo výčet: otázka nevznikne', function () {
    $company = Companies::create('Hájek podlahy');
    $room = ReplyTurns::room($company);

    $model = watcherAsksWith($company, $room, ['question' => 'Dáš zákazníkovi slevu?', 'topic_kind' => 'price']);

    expect(ReplyTurns::results($model)[0][1])->toBeTrue()
        ->and(topicCardsOf($company))->toBe([]);
});

it('výčet témat je jeden: předání i otázka sdílejí témata rozhodnutí', function () {
    expect(HandoffContent::TOPICS)->toBe(DecisionTopic::TOPICS);
});

it('chyba confirm_offered_time radí podržet termín, na stejný čas se přes ask_tradesman neptá', function () {
    expect(ConfirmOfferedTimeTool::NOT_OFFERED)->toContain('hold_appointment')
        ->and(ConfirmOfferedTimeTool::NOT_OFFERED)->toContain('neptej');
});
