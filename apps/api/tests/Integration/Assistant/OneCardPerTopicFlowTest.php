<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Tools\AskTradesman\AskTradesmanTool;
use App\Domain\Assistant\Tools\ConfirmOfferedTime\ConfirmOfferedTimeTool;
use App\Domain\Assistant\Tools\TextQuestion\OneCardPerTopic;
use App\Domain\Assistant\Tools\TurnQuestion;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Informing\About;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Subjects\Room\RoomSubject;
use App\Domain\Proposals\Types\Question\DecisionTopic;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\HoldTurns;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Proposals;
use Tests\Support\Risk\GrantedAreas;
use Tests\Support\Rooms;

/*
 * Jedno rozhodnutí, jedna karta (#1181) ve skutečném toku tahu zákazníka, šev 3 s fake modelem:
 *
 * | Situace | Výsledek |
 * |---|---|
 * | `create_appointment` a pak `ask_tradesman` s `work_date` v jednom tahu | jedna karta termínu, otázka nevznikne |
 * | totéž se srážkou (kartu dá až návrh řešení z myšlení, #352) | otázka nevznikne |
 * | `confirm_offered_time` bez nabídnutého času, pak podržení a otázka na termín | jedna karta termínu |
 * | podržení a pak `reply_customer` s tvrzením `handoff` `work_date` v jednom tahu | jedna karta termínu, předání nevznikne |
 * | podržení se srážkou a pak tvrzení `handoff` `work_date` v jednom tahu | předání nevznikne |
 * | `ask_tradesman` s `work_date` a pak podržení (i se srážkou) v jednom tahu | otázka se stáhne, čeká jen karta termínu |
 * | otázka z dřívějšího tahu, podržení k jiné věci v dalším tahu | otázka zůstane (jiná zakázka téhož zákazníka) |
 * | `ask_tradesman` a pak rovnou domluvené podržení v jednom tahu | otázka se stáhne |
 * | čeká karta termínu, další tah předá `work_date` tvrzením | jedna karta, řemeslník oznámení „Znovu píše zákazník“ |
 * | čeká otázka slevy z `ask_tradesman`, další tah předá slevu tvrzením | totéž |
 * | čeká otázka `other` z `ask_tradesman`, další tah předá `other` tvrzením | nové předání vedle otázky, bez oznámení |
 *
 * „Teď“ je pondělí 9. 11. 2026 10:00.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Turns::registerTestModules();
    Proposals::registerTestModules();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    Queue::fake();
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    GrantedAreas::install(false);
});

afterEach(fn () => HoldTurns::repair());

const FLOW_TIME_QUESTION = 'Zákazník chce středu 11. 11. v 9:00. Potvrdíš ho?';

/**
 * Tah zákazníka scény, ve kterém model postupně dostane odpovědi `$replies` a pak už nic; vrátí model.
 *
 * @param  list<Reply|Closure>  $replies
 */
function flowTurn(Appointments $scene, array $replies): FakeModel
{
    $model = FakeModel::swap([...$replies, Reply::withText('Hotovo.'), ReplyTurns::forcedFails()]);
    Turns::run($scene->company, HoldTurns::room($scene));

    return $model;
}

function flowAskDate(string $id = 'call_ask'): Reply
{
    return Reply::withToolCall(AskTradesmanTool::NAME, ['question' => FLOW_TIME_QUESTION, 'topic_kind' => DecisionTopic::WORK_DATE], id: $id);
}

function flowHold(Appointments $scene): Reply
{
    return HoldTurns::call(HoldTurns::input(Appointments::slot('2026-11-11 09:00'), $scene->jobId));
}

/** @return list<Proposal> návrhy firmy druhu `$type` od nejstaršího, k místnosti i k termínu */
function flowProposals(Appointments $scene, string $type): array
{
    return CompanyContext::run($scene->company->id, fn () => array_values(Proposal::query()->where('type', $type)->orderBy('created_at')->orderBy('id')->get()->all()));
}

/** @return list<string> texty zpráv řemeslníkovi */
function flowNotices(Appointments $scene): array
{
    return array_map(fn (Proposal $notice) => (string) ($notice->payload['text'] ?? ''), flowProposals($scene, 'notice'));
}

/** Výsledek volání `ask_tradesman` z posledního volání modelu v tahu. */
function flowAskResult(FakeModel $model): string
{
    $results = ReplyTurns::results($model);

    return $results[array_key_last($results)][0];
}

it('podržení a pak ask_tradesman s work_date v jednom tahu: jedna karta termínu, otázka nevznikne', function () {
    $scene = Appointments::scene();

    $model = flowTurn($scene, [flowHold($scene), flowAskDate()]);
    HoldTurns::consumers();

    [$card] = flowProposals($scene, 'question');
    expect(HoldTurns::questions($scene))->toBe(['appointment_request'])
        ->and(flowAskResult($model))->toStartWith(sprintf(OneCardPerTopic::ALREADY_DECIDING, $card->id, ''))
        // Kartu řemeslník z tohoto tahu právě dostal: oznámení by byl šum.
        ->and(flowNotices($scene))->toBe([])
        ->and(Turns::handoffs($scene->company))->toBe([]);
});

it('podržení se srážkou a pak ask_tradesman s work_date: otázka nevznikne, kartu dá až návrh řešení z myšlení (#352)', function () {
    $scene = Appointments::scene();
    $other = $scene->otherCustomer();
    $other->held($other->customer(), Appointments::slot('2026-11-11 09:00'));

    $model = flowTurn($scene, [flowHold($scene), flowAskDate()]);
    HoldTurns::consumers();

    expect(flowAskResult($model))->toStartWith(OneCardPerTopic::ASKED_IN_TURN)
        ->and(HoldTurns::questions($scene))->toBe([])
        ->and(Turns::handoffs($scene->company))->toBe([]);
});

it('confirm_offered_time bez nabídnutého času, pak podržení a otázka na termín: jedna karta termínu', function () {
    $scene = Appointments::scene();
    $confirm = Reply::withToolCall(ConfirmOfferedTimeTool::NAME, ['starts_at' => '2026-11-11T09:00:00+01:00'], id: 'call_confirm');

    $model = flowTurn($scene, [$confirm, flowHold($scene), flowAskDate()]);
    HoldTurns::consumers();

    expect(ReplyTurns::results($model)[0][0])->toStartWith(ConfirmOfferedTimeTool::NOT_OFFERED)
        ->and(HoldTurns::questions($scene))->toBe(['appointment_request'])
        ->and(Turns::handoffs($scene->company))->toBe([]);
});

it('podržení a pak tvrzení handoff s work_date v jednom tahu: jedna karta termínu, předání nevznikne', function () {
    $scene = Appointments::scene();

    flowTurn($scene, [flowHold($scene), ReplyTurns::call('Zeptám se.', [['kind' => 'handoff', 'topic_kind' => DecisionTopic::WORK_DATE, 'requested_discount_bp' => null, 'quote_id' => null]])]);
    HoldTurns::consumers();

    expect(HoldTurns::questions($scene))->toBe(['appointment_request'])
        ->and(flowNotices($scene))->toBe([]);
});

it('podržení se srážkou a pak tvrzení handoff s work_date v jednom tahu: předání nevznikne, kartu dá návrh řešení z myšlení (#352)', function () {
    $scene = Appointments::scene();
    $other = $scene->otherCustomer();
    $other->held($other->customer(), Appointments::slot('2026-11-11 09:00'));

    flowTurn($scene, [flowHold($scene), ReplyTurns::call('Zeptám se.', [['kind' => 'handoff', 'topic_kind' => DecisionTopic::WORK_DATE, 'requested_discount_bp' => null, 'quote_id' => null]])]);
    HoldTurns::consumers();

    expect(HoldTurns::questions($scene))->toBe([])
        ->and(Turns::handoffs($scene->company))->toBe([]);
});

it('ask_tradesman s work_date a pak podržení v jednom tahu: otázka se stáhne, čeká jen karta termínu', function (bool $collision, array $kinds) {
    $scene = Appointments::scene();
    if ($collision) {
        $other = $scene->otherCustomer();
        $other->held($other->customer(), Appointments::slot('2026-11-11 09:00'));
    }

    flowTurn($scene, [flowAskDate(), flowHold($scene)]);
    HoldTurns::consumers();

    $pending = CompanyContext::run($scene->company->id, fn () => Proposal::query()->where('type', 'question')->where('status', 'pending')->get()->map(fn (Proposal $card) => $card->payload['kind'])->all());
    expect($pending)->toBe($kinds)
        ->and(HoldTurns::questions($scene))->toEqualCanonicalizing(['text', ...$kinds]);
})->with([
    'srážka: kartu dá až návrh řešení z myšlení (#352)' => [true, []],
    'bez srážky' => [false, ['appointment_request']],
]);

it('otázka z dřívějšího tahu k jiné zakázce zůstane: podržení stahuje jen otázky téhož tahu', function () {
    $scene = Appointments::scene();
    flowTurn($scene, [flowAskDate()]);
    [$earlier] = flowProposals($scene, 'question');
    Rooms::sms($scene->company, '+420777123456', 'A ještě bych chtěl zaměřit koupelnu.');

    flowTurn($scene, [flowHold($scene)]);
    HoldTurns::consumers();

    // Dřívější otázka je z opravdového tahu (turn_id): filtr podle tahu odliší její tah od tahu podržení.
    expect($earlier->turn_id)->not->toBeNull()
        ->and(Proposals::load($scene->company, $earlier->id)->status->value)->toBe('pending')
        ->and(HoldTurns::questions($scene))->toContain('appointment_request');
});

it('rovnou domluvené podržení (povolená oblast) stáhne otázku téhož tahu k témuž termínu', function () {
    $scene = Appointments::scene();
    GrantedAreas::install(true, onlyFor: $scene->customerId);

    flowTurn($scene, [flowAskDate(), flowHold($scene)]);
    HoldTurns::consumers();

    $pending = CompanyContext::run($scene->company->id, fn () => Proposal::query()->where('type', 'question')->where('status', 'pending')->count());
    expect($pending)->toBe(0)
        ->and(HoldTurns::questions($scene))->toBe(['text']);
});

it('k tématu čeká karta, další tah předá věc tvrzením: totéž rozhodnutí je jedna karta s oznámením, other nové předání', function (array $card, array $claim, int $handoffs, array $notices) {
    $scene = Appointments::scene();
    $room = HoldTurns::room($scene);
    $id = Proposals::id(Proposals::send($scene->company, new RaiseProposal('question', RoomSubject::NAME, $room, $card, (string) Str::uuid7(), about: About::card())));
    Rooms::sms($scene->company, '+420777123456', 'Tak jak to bude?');

    flowTurn($scene, [ReplyTurns::call('Zeptám se.', [['kind' => 'handoff', ...$claim, 'quote_id' => null]])]);

    expect(array_map(fn (Proposal $question) => $question->id, flowProposals($scene, 'question'))[0])->toBe($id)
        ->and(flowProposals($scene, 'question'))->toHaveCount(1 + $handoffs)
        ->and(Turns::handoffs($scene->company))->toHaveCount($handoffs)
        ->and(flowNotices($scene))->toBe($notices);
})->with([
    'karta termínu a předání termínu' => [
        ['kind' => 'appointment_request', 'appointment_id' => '00000000-0000-4000-8000-000000000001', 'version' => 1],
        ['topic_kind' => DecisionTopic::WORK_DATE, 'requested_discount_bp' => null],
        0,
        [TurnQuestion::CUSTOMER_BACK],
    ],
    'otázka slevy a předání slevy s částkou' => [
        ['kind' => 'text', 'text' => 'Zákazník chce slevu. Dáš mu ji?', 'topic_kind' => DecisionTopic::DISCOUNT],
        ['topic_kind' => DecisionTopic::DISCOUNT, 'requested_discount_bp' => 2000],
        0,
        [TurnQuestion::CUSTOMER_BACK],
    ],
    // „Jiné“ není jedno rozhodnutí (#399): předání other se shoduje jen s předáním other, ne s otázkou other.
    'otázka other a předání other' => [
        ['kind' => 'text', 'text' => 'Odvezeš i starý kotel?', 'topic_kind' => DecisionTopic::OTHER],
        ['topic_kind' => DecisionTopic::OTHER, 'requested_discount_bp' => null],
        1,
        [],
    ],
]);
