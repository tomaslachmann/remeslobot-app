<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\Internal\TurnRecord;
use App\Domain\Assistant\Modes\Watcher\Cues\Actions\RecordCue;
use App\Domain\Assistant\Modes\Watcher\Cues\CueKind;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Assistant\Tools\AskForDecision\AskForDecisionTool;
use App\Domain\Assistant\Tools\AskTradesman\AskTradesmanTool;
use App\Domain\Assistant\Tools\TextQuestion\OneCardPerTopic;
use App\Domain\Assistant\Tools\TextQuestion\TextQuestion;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnQuestion;
use App\Domain\Company\Company;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Actions\WithdrawProposal;
use App\Domain\Proposals\Informing\About;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\Subjects\Room\RoomSubject;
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
 * | tah zákazníka: karta termínu čeká, `ask_tradesman` s `work_date` | nic nevznikne ani předání, řemeslník dostane oznámení |
 * | tah zákazníka: otázka slevy čeká | bez `replaces` odmítnuto s radou k `replaces`; s `replaces` nahrazeno, čeká zase jedna |
 * | tah zákazníka: sleva a termín v jednom tahu | dvě karty, každá se svým tématem |
 * | téma mimo výčet | otázka nevznikne |
 * | obnovené volání po pádu | model dostane uložený výsledek, ne odmítnutí na vlastní kartu |
 * | nahrazení s `topic_kind` other | nástupce převezme téma předchůdce, další otázka téhož tématu neprojde |
 * | karta, na kterou dřívější volání tahu odkázalo, mezitím přestala čekat | další otázka k tématu vznikne |
 *
 * Podržení termínu a předání z tvrzení `handoff` vedle karty téhož tématu jsou v `OneCardPerTopicFlowTest`.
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
    return Proposals::id(Proposals::send($company, new RaiseProposal('question', RoomSubject::NAME, $room, $payload, (string) Str::uuid7(), about: About::card())));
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
function topicCardsOf(Company $company, ?ProposalStatus $status = null, ?string $type = null): array
{
    return CompanyContext::run($company->id, fn () => Proposal::query()->when($status !== null, fn ($query) => $query->where('status', $status))
        ->when($type !== null, fn ($query) => $query->where('type', $type))->orderBy('created_at')->orderBy('id')->get()->all());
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
    'předání platby (#1522)' => [[...TOPIC_CARD_HANDOFF, 'topic_kind' => 'payment', 'payment' => ['invoice' => null]], DecisionTopic::PAYMENT],
]);

it('jiné téma nebo other: otázka vedle karty termínu projde', function (array $topic) {
    $company = Companies::create('Hájek podlahy');
    $room = ReplyTurns::room($company);
    topicCard($company, $room, TOPIC_CARD_REQUEST);

    $model = watcherAsksWith($company, $room, ['question' => 'Dáš zákazníkovi slevu 10 %?', ...$topic]);

    expect(ReplyTurns::results($model)[0][0])->toStartWith(AskForDecisionTool::ASKED)
        ->and(topicCardsOf($company))->toHaveCount(2)
        ->and(topicCardsOf($company)[1]->payload)->toBe(['kind' => 'text', 'text' => 'Dáš zákazníkovi slevu 10 %?', ...$topic]);
})->with([
    'sleva' => [['topic_kind' => DecisionTopic::DISCOUNT]],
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

it('tah zákazníka: k termínu čeká karta, kterou nahradit nejde: ask_tradesman nic nezaloží, předání nevznikne a řemeslník dostane oznámení', function () {
    $company = Companies::create('Hájek podlahy');
    $room = ReplyTurns::room($company);
    $card = topicCard($company, $room, TOPIC_CARD_REQUEST);

    $model = customerAsks($company, $room, [[AskTradesmanTool::NAME, ['question' => TOPIC_TIME_QUESTION, 'topic_kind' => DecisionTopic::WORK_DATE]]]);

    [$result, $isError] = ReplyTurns::results($model)[0];
    expect($isError)->toBeFalse()
        ->and($result)->toStartWith(sprintf(OneCardPerTopic::ALREADY_DECIDING, $card, ''))
        ->and($result)->not->toContain(OneCardPerTopic::REPLACES_HINT)
        ->and(array_map(fn (Proposal $proposal) => $proposal->id, topicCardsOf($company, type: 'question')))->toBe([$card])
        ->and(array_map(fn (Proposal $proposal) => $proposal->payload['text'], topicCardsOf($company, type: 'notice')))->toBe([TurnQuestion::CUSTOMER_BACK])
        ->and(Turns::handoffs($company))->toBe([]);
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
    expect($results[0][0])->toStartWith(sprintf(OneCardPerTopic::ALREADY_DECIDING, $first, ': Zákazník chce slevu. Dáš mu ji?').OneCardPerTopic::REPLACES_HINT)
        ->and(topicCardsOf($company, type: 'notice'))->toBe([])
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

it('obnovené volání po pádu najde vlastní kartu: model dostane stejný výsledek, ne odmítnutí, a druhá karta nevznikne', function () {
    $company = Companies::create('Hájek podlahy');
    $room = ReplyTurns::room($company);
    $input = ['question' => 'Zákazník chce slevu. Dáš mu ji?', 'topic_kind' => DecisionTopic::DISCOUNT];
    customerAsks($company, $room, [[AskTradesmanTool::NAME, $input]]);
    [$card] = topicCardsOf($company);
    $turn = CompanyContext::run($company->id, fn () => TurnRecord::query()->findOrFail($card->turn_id))->turn();

    $outcome = app(AskTradesmanTool::class)->run(new ToolCall('call_0', AskTradesmanTool::NAME, json_encode($input, JSON_THROW_ON_ERROR)), new ToolRun($turn, (string) $card->idempotency_key, Actor::assistant($company->id)));

    expect($outcome->isError)->toBeFalse()
        ->and($outcome->text)->toStartWith(AskTradesmanTool::ASKED)
        ->and($outcome->proposalId)->toBe($card->id)
        ->and(array_map(fn (Proposal $proposal) => $proposal->id, topicCardsOf($company)))->toBe([$card->id]);
});

it('nahrazení s other převezme téma předchůdce: další otázka se slevou druhou kartu nezaloží', function () {
    $company = Companies::create('Hájek podlahy');
    $room = ReplyTurns::room($company);
    customerAsks($company, $room, [[AskTradesmanTool::NAME, ['question' => 'Zákazník chce slevu. Dáš mu ji?', 'topic_kind' => DecisionTopic::DISCOUNT]]]);
    $first = topicCardsOf($company)[0]->id;
    Rooms::sms($company, '+420777123456', 'Objednám i schody.');
    customerAsks($company, $room, [[AskTradesmanTool::NAME, ['topic_kind' => 'other', 'question' => 'Zákazník chce slevu, objedná i schody. Dáš mu ji?', 'replaces' => $first]]]);
    [$successor] = topicCardsOf($company, ProposalStatus::Pending);
    Rooms::sms($company, '+420777123456', 'Tak co ta sleva?');

    $model = customerAsks($company, $room, [[AskTradesmanTool::NAME, ['question' => 'Dáš zákazníkovi tu slevu?', 'topic_kind' => DecisionTopic::DISCOUNT]]]);

    expect($successor->payload['topic_kind'])->toBe('other')
        ->and(ReplyTurns::results($model)[0][0])->toStartWith(sprintf(OneCardPerTopic::ALREADY_DECIDING, $successor->id, ': Zákazník chce slevu, objedná i schody. Dáš mu ji?').OneCardPerTopic::REPLACES_HINT)
        ->and(array_map(fn (Proposal $proposal) => $proposal->id, topicCardsOf($company, ProposalStatus::Pending)))->toBe([$successor->id]);
});

it('karta, na kterou dřívější volání tahu odkázalo, mezitím přestala čekat: další otázka k tématu vznikne', function () {
    $company = Companies::create('Hájek podlahy');
    $room = ReplyTurns::room($company);
    $card = topicCard($company, $room, TOPIC_CARD_REQUEST);
    $ask = ['question' => TOPIC_TIME_QUESTION, 'topic_kind' => DecisionTopic::WORK_DATE];
    $model = FakeModel::swap([
        Reply::withToolCall(AskTradesmanTool::NAME, $ask, id: 'call_0'),
        function () use ($company, $card, $ask): Reply {
            // Řemeslník kartu vyřídí mezi dvěma odpověďmi téhož tahu.
            app(Actions::class)->run(Actor::assistant($company->id), new WithdrawProposal($card), 'withdraw:'.$card);

            return Reply::withToolCall(AskTradesmanTool::NAME, $ask, id: 'call_1');
        },
        Reply::withText('Zeptám se.'),
        ReplyTurns::forcedFails(),
    ]);

    Turns::run($company, $room);

    $results = ReplyTurns::results($model);
    $questions = topicCardsOf($company, ProposalStatus::Pending, 'question');
    expect($results[0][0])->toStartWith(sprintf(OneCardPerTopic::ALREADY_DECIDING, $card, ''))
        ->and($results[1][0])->toStartWith(AskTradesmanTool::ASKED)
        ->and($questions)->toHaveCount(1)
        ->and($questions[0]->payload)->toMatchArray(['kind' => 'text', 'topic_kind' => DecisionTopic::WORK_DATE]);
});

it('ask_tradesman bez topic_kind: otázka nevznikne a model dostane chybu, ať se pojistka neobejde', function () {
    $company = Companies::create('Hájek podlahy');
    $room = ReplyTurns::room($company);

    $model = customerAsks($company, $room, [[AskTradesmanTool::NAME, ['question' => 'Zákazník chce slevu. Dáš mu ji?']]]);

    expect(ReplyTurns::results($model)[0][0])->toStartWith(TextQuestion::NO_TOPIC)
        ->and(ReplyTurns::results($model)[0][1])->toBeTrue()
        // Tah skončil bez otázky, takže řemeslník dostane jen předání ze zálohy.
        ->and(array_map(fn (Proposal $card) => $card->payload['kind'], topicCardsOf($company)))->toBe(['handoff']);
});
