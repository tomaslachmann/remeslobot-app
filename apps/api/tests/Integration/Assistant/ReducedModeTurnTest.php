<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\FallbackReason;
use App\Domain\Assistant\Internal\TurnRecord;
use App\Domain\Assistant\Replies\HandoffTemplate;
use App\Domain\Assistant\Replies\ReceiptConfirmationTemplate;
use App\Domain\Assistant\Skips\DailyTurnCap\DailyTurnCap;
use App\Domain\Assistant\Skips\TurnSkips;
use App\Domain\Assistant\TurnFailed;
use App\Domain\Company\Actions\SwitchReducedMode;
use App\Domain\Company\Company;
use App\Domain\Company\ReducedMode\Reasons\HardCap\HardCapReason;
use App\Domain\Company\ReducedMode\Reasons\PaymentFailed\PaymentFailedReason;
use App\Domain\Company\ReducedMode\Reasons\TrialEnd\TrialEndReason;
use App\Domain\Proposals\TurnKey;
use App\Domain\Rooms\IncomingMessage;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\RoomCustomer;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Assistant\PhoneTestMode;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\CompanySpends;
use Tests\Support\Outbound;
use Tests\Support\Proposals;
use Tests\Support\Rooms;
use Tests\Support\Rooms\RecordingOutbound;
use Tests\Support\Subscriptions;
use Tests\Support\Users\NamedMembers;

/*
 * Zákazník v úsporném režimu a nad tvrdým stropem útraty (#1121, CONTEXT: Úsporný režim, návrh §1.6) přes šev tahu
 * s fake modelem: tah `customer` model nezavolá, zákazník dostane jen potvrzení příjmu (text zakladatele 16. 11. 2026)
 * pod klíčem zálohy, jednou za den firmy (zakladatel 17. 11. 2026), a řemeslník předání ke každému tahu, takže zpráva
 * zákazníka se neztratí. Pod tvrdým stropem a mimo úsporný režim běží tah s modelem; tah řemeslníka se pojistky
 * netýká. Kurz 20 Kč/USD: 50 000 mikro-USD = 1 Kč.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Proposals::registerTestModules();
    Turns::registerTestModules();
});

afterEach(fn () => Turns::repairInserts());

const RECEIPT_PHONE = '+420777123456';

const RECEIPT_TEXT = 'Děkuji za zprávu, předám ji řemeslníkovi a ozve se vám, jakmile to půjde.';

/** Útrata firmy za `$crowns` Kč 20. 11. 2026, kdy test běží (kurz 20 Kč/USD). */
function receiptSpent(Company $company, int $crowns): void
{
    test()->travelTo(CarbonImmutable::parse('2026-11-20 10:00', 'Europe/Prague'));
    Turns::startAt(CarbonImmutable::parse('2026-11-20 10:00', 'Europe/Prague'));
    DB::connection(Connections::OWNER)->table('usd_exchange_rates')->insert(['valid_on' => '2026-10-01', 'amount' => 1, 'rate_millicrowns' => 20_000]);
    CompanySpends::table()->insert([
        'company_id' => $company->id, 'local_date' => '2026-11-20', 'mode' => 'customer',
        'cost_microusd' => $crowns * 50_000, 'estimated_calls' => 0, 'unknown_usage_calls' => 0,
    ]);
}

/** Zpráva zákazníka a tah nad ní; vrátí místnost a tah, který proběhl. */
function receiptRun(Company $company): array
{
    $room = (string) Rooms::sms($company, RECEIPT_PHONE, 'Dobrý den, kape mi baterie.')->roomId;
    Turns::run($company, $room);
    $turns = Turns::all($company);

    return [$room, end($turns)];
}

/** Další zpráva zákazníka v místnosti `$room` a tah nad ní; vrátí tah, který proběhl. */
function receiptAgain(Company $company, string $room, string $body): object
{
    Rooms::sms($company, RECEIPT_PHONE, $body);
    Turns::run($company, $room);
    $turns = Turns::all($company);

    return end($turns);
}

/**
 * Šablona a původ odchozích zpráv místnosti: potvrzení příjmu odpovědí není, jde s původem `handoff` (#529).
 *
 * @return list<array{0: string|null, 1: string}>
 */
function receiptOrigins(Company $company, string $room): array
{
    return CompanyContext::run($company->id, fn () => DB::table('room_messages')->where('room_id', $room)->where('direction', 'outbound')
        ->orderBy('created_at')->orderBy('id')->get(['template', 'initiated_by'])->map(fn (object $m) => [$m->template, $m->initiated_by])->all());
}

/** @return list<array{template: string|null, key: string}> */
function receiptSent(): array
{
    return array_map(fn (array $sent) => ['template' => RecordingOutbound::template($sent['message']), 'key' => $sent['key']], RecordingOutbound::$sent);
}

it('v úsporném režimu s jakýmkoli důvodem: model se nezavolá, zákazník jen potvrzení příjmu a řemeslník předání', function (string $reason, bool $payments) {
    $a = Companies::create('Hájek instalatérství');
    Subscriptions::payments($payments);
    CompanyActions::run($a, SwitchReducedMode::enter($reason));
    $model = FakeModel::swap([]);

    [$room, $turn] = receiptRun($a);

    expect($model->prompts())->toBe([])
        ->and($turn->state)->toBe('done')
        ->and($turn->error)->toBeNull()
        ->and(receiptSent())->toBe([['template' => ReceiptConfirmationTemplate::NAME, 'key' => TurnKey::final($turn->id)]])
        ->and(Turns::outbound($a, $room))->toHaveCount(1)
        ->and(Turns::outbound($a, $room)[0]['body'])->toEndWith(RECEIPT_TEXT)
        ->and(receiptOrigins($a, $room))->toBe([[ReceiptConfirmationTemplate::NAME, 'handoff']])
        ->and(Turns::handoffs($a))->toEqual([Turns::handoff($turn, 'reduced_mode', customerNotified: true)]);
})->with([
    [HardCapReason::NAME, false],
    [TrialEndReason::NAME, true],
    [PaymentFailedReason::NAME, true],
]);

it('potvrzení jednou za den firmy: další tahy téhož dne bez modelu a bez zprávy, řemeslník předání ke každému', function () {
    $a = Companies::create('Hájek instalatérství');
    CompanyActions::run($a, SwitchReducedMode::enter(HardCapReason::NAME));
    $model = FakeModel::swap([]);

    [$room, $first] = receiptRun($a);
    $second = receiptAgain($a, $room, 'Haló?');
    $third = receiptAgain($a, $room, 'Ještě jednou.');

    expect($model->prompts())->toBe([])
        ->and(receiptSent())->toBe([['template' => ReceiptConfirmationTemplate::NAME, 'key' => TurnKey::final($first->id)]])
        ->and([$second->state, $third->state])->toBe(['done', 'done'])
        ->and(Turns::handoffs($a))->toEqual([
            Turns::handoff($first, 'reduced_mode', customerNotified: true),
            Turns::handoff($second, 'over_reduced_mode', customerNotified: false),
            Turns::handoff($third, 'over_reduced_mode', customerNotified: false),
        ]);
    // Vlastní potvrzení se nepočítá: první tah převzatý po pádu až po odeslání dopadne zase `reduced_mode`.
    $resumed = CompanyContext::run($a->id, fn () => TurnRecord::query()->findOrFail($first->id)->turn());
    expect(app(TurnSkips::class)->reason($resumed))->toBe(FallbackReason::ReducedMode);
});

it('potvrzení počítá den firmy v jejím pásmu, ne den UTC', function (string $receiptAt, FallbackReason $expected) {
    $zone = 'Europe/Prague';
    $this->travelTo(CarbonImmutable::parse('2026-11-17 00:30', $zone));
    Turns::startAt(CarbonImmutable::parse('2026-11-17 00:30', $zone));
    $a = Companies::create('Hájek instalatérství');
    Subscriptions::payments();
    CompanyActions::run($a, SwitchReducedMode::enter(TrialEndReason::NAME));
    FakeModel::swap([]);
    [$room] = receiptRun($a);
    DB::connection(Connections::OWNER)->table('room_messages')->where('template', ReceiptConfirmationTemplate::NAME)
        ->update(['created_at' => CarbonImmutable::parse($receiptAt, $zone)->format('Y-m-d H:i:s.uP')]);
    $id = (string) Str::uuid7();
    DB::connection(Connections::OWNER)->table('assistant_turns')->insert([
        'id' => $id, 'company_id' => $a->id, 'mode' => 'customer', 'subject_type' => 'room', 'subject_id' => $room, 'trigger' => 'message',
        'last_input_id' => Rooms::sms($a, RECEIPT_PHONE, 'Haló?')->messageId, 'agent_version' => 'test-1', 'state' => 'done',
        'created_at' => CarbonImmutable::now()->format('Y-m-d H:i:s.uP'),
    ]);
    $turn = CompanyContext::run($a->id, fn () => TurnRecord::query()->findOrFail($id)->turn());

    expect(app(TurnSkips::class)->reason($turn))->toBe($expected);
})->with([
    // 00:30 v Praze je v UTC ještě 16. 11.
    'potvrzení dnes v 00:00 firmy, v UTC včera' => ['2026-11-17 00:00', FallbackReason::OverReducedMode],
    'potvrzení včera v 23:59:59 firmy' => ['2026-11-16 23:59:59', FallbackReason::ReducedMode],
    // Konec dne je výlučný: tah, který začal 17. 11., potvrzení z dalšího dne firmy nezastaví.
    'potvrzení zítra v 00:00 firmy' => ['2026-11-18 00:00', FallbackReason::ReducedMode],
]);

it('nad tvrdým stropem ještě bez přepnutí do úsporného režimu: model se nezavolá, zákazník jen potvrzení příjmu', function () {
    $a = Companies::create('Hájek instalatérství');
    receiptSpent($a, 300);
    $model = FakeModel::swap([]);

    [, $turn] = receiptRun($a);

    expect($model->prompts())->toBe([])
        ->and(receiptSent())->toBe([['template' => ReceiptConfirmationTemplate::NAME, 'key' => TurnKey::final($turn->id)]])
        ->and(Turns::handoffs($a))->toEqual([Turns::handoff($turn, 'reduced_mode', customerNotified: true)]);
});

it('pod tvrdým stropem (i nad měkkým) a mimo úsporný režim tah běží s modelem a potvrzení příjmu nepřijde', function () {
    $a = Companies::create('Hájek instalatérství');
    receiptSpent($a, 299);
    $model = FakeModel::swap([Reply::withText('Předám to.'), ReplyTurns::forcedFails()]);

    [, $turn] = receiptRun($a);

    // Odpověď z modelu neprošla, záloha je běžná `no_customer_reply` se šablonou předání.
    expect($model->prompts())->toHaveCount(2)
        ->and(receiptSent())->toBe([['template' => HandoffTemplate::NAME, 'key' => TurnKey::final($turn->id)]])
        ->and(array_column(array_column(Turns::handoffs($a), 'payload'), 'reason'))->toBe(['no_customer_reply']);
});

it('potvrzení příjmu jmenuje zastupovaného člena ve 3. pádě', function () {
    $a = Companies::create('Hájek podlahy');
    NamedMembers::add($a, 'Petr Hájek', 'male', NamedMembers::HAJEK);
    CompanyActions::run($a, SwitchReducedMode::enter(HardCapReason::NAME));
    FakeModel::swap([]);

    [$room] = receiptRun($a);

    expect(Turns::outbound($a, $room)[0]['body'])->toEndWith('Děkuji za zprávu, předám ji panu Hájkovi a ozve se vám, jakmile to půjde.');
});

it('v režimu „mluvím jen já“ potvrzení příjmu odejde jako šablona předání', function () {
    // Skutečná fronta odchozích zpráv: hranici „mluvím jen já“ hlídá až zařazení zprávy (`QueueMessage`).
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    Queue::fake();
    $a = Companies::create('Hájek instalatérství');
    CompanyActions::run($a, SwitchReducedMode::enter(HardCapReason::NAME));
    $room = (string) Rooms::sms($a, RECEIPT_PHONE, 'Dobrý den, kape mi baterie.')->roomId;
    Outbound::silent($a, (string) CompanyContext::run($a->id, fn () => RoomCustomer::of($room)));
    $model = FakeModel::swap([]);

    Turns::run($a, $room);

    expect($model->prompts())->toBe([])
        ->and(Turns::outbound($a, $room))->toHaveCount(1)
        ->and(Turns::outbound($a, $room)[0]['body'])->toEndWith(RECEIPT_TEXT)
        ->and(receiptOrigins($a, $room))->toBe([[ReceiptConfirmationTemplate::NAME, 'handoff']]);
});

it('nad denním stropem tahů rozhoduje úsporný režim: zákazník dostane jen jedno potvrzení dne, ne šablonu předání', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = (string) Rooms::sms($a, RECEIPT_PHONE, 'Dobrý den, kape mi baterie.')->roomId;
    $answered = CompanyContext::run($a->id, fn () => DB::table('room_messages')->where('room_id', $room)->value('id'));
    DB::connection(Connections::OWNER)->table('assistant_turns')->insert(array_map(fn () => [
        'id' => (string) Str::uuid7(), 'company_id' => $a->id, 'mode' => 'customer', 'subject_type' => 'room', 'subject_id' => $room,
        'trigger' => 'message', 'last_input_id' => $answered, 'agent_version' => 'test-1', 'state' => 'done',
    ], range(1, DailyTurnCap::PER_DAY - 1)));
    CompanyActions::run($a, SwitchReducedMode::enter(HardCapReason::NAME));
    $model = FakeModel::swap([]);

    $fortieth = receiptAgain($a, $room, 'Haló?');
    $overCap = receiptAgain($a, $room, 'Odpovězte!');

    expect($model->prompts())->toBe([])
        ->and(receiptSent())->toBe([['template' => ReceiptConfirmationTemplate::NAME, 'key' => TurnKey::final($fortieth->id)]])
        ->and(Turns::handoffs($a))->toEqual([
            Turns::handoff($fortieth, 'reduced_mode', customerNotified: true),
            Turns::handoff($overCap, 'over_reduced_mode', customerNotified: false),
        ]);
});

it('vrácené, stažené ani nedoručené potvrzení se nepočítá: další zpráva dne dostane potvrzení znovu', function (OutboundStatus $dropped) {
    $a = Companies::create('Hájek instalatérství');
    CompanyActions::run($a, SwitchReducedMode::enter(HardCapReason::NAME));
    $model = FakeModel::swap([]);
    [$room, $first] = receiptRun($a);
    DB::connection(Connections::OWNER)->table('room_messages')->where('idempotency_key', TurnKey::final($first->id))->update(['status' => $dropped->value]);

    $second = receiptAgain($a, $room, 'Haló?');

    expect($model->prompts())->toBe([])
        ->and(array_column(receiptSent(), 'key'))->toBe([TurnKey::final($first->id), TurnKey::final($second->id)])
        ->and(Turns::handoffs($a)[1])->toEqual(Turns::handoff($second, 'reduced_mode', customerNotified: true));
})->with(OutboundStatus::dropped());

it('druhý den s čekající kartou předání: potvrzení je slib, druhé zákazník nedostane, řemeslník předání ano (#227)', function () {
    $a = Companies::create('Hájek instalatérství');
    CompanyActions::run($a, SwitchReducedMode::enter(HardCapReason::NAME));
    $model = FakeModel::swap([]);
    [$room, $first] = receiptRun($a);

    $this->travelTo(CarbonImmutable::now()->addDay());
    $second = receiptAgain($a, $room, 'Haló?');

    expect($model->prompts())->toBe([])
        ->and(array_column(receiptSent(), 'key'))->toBe([TurnKey::final($first->id)])
        ->and(receiptOrigins($a, $room))->toBe([[ReceiptConfirmationTemplate::NAME, 'handoff']])
        ->and(array_column(Turns::handoffs($a), 'turn_id'))->toBe([$first->id, $second->id]);
});

it('potvrzení v jiné místnosti se nepočítá: zákazník je místnost jako u denního stropu', function () {
    $a = Companies::create('Hájek instalatérství');
    CompanyActions::run($a, SwitchReducedMode::enter(HardCapReason::NAME));
    $model = FakeModel::swap([]);
    [, $other] = receiptRun($a);
    $room = (string) Rooms::sms($a, '+420602111222', 'Dobrý den, nejde mi světlo.')->roomId;

    Turns::run($a, $room);
    $turns = Turns::all($a);
    $turn = end($turns);

    expect($model->prompts())->toBe([])
        ->and(array_column(receiptSent(), 'key'))->toBe([TurnKey::final($other->id), TurnKey::final($turn->id)])
        ->and(Turns::handoffs($a)[1])->toEqual(Turns::handoff($turn, 'reduced_mode', customerNotified: true));
});

it('hovor (tah phone) v úsporném režimu model nezavolá a zákazník dostane potvrzení příjmu', function () {
    PhoneTestMode::register();
    $a = Companies::create('Hájek instalatérství');
    Subscriptions::payments();
    CompanyActions::run($a, SwitchReducedMode::enter(PaymentFailedReason::NAME));
    $room = (string) Rooms::sms($a, RECEIPT_PHONE, 'Dobrý den, kape mi baterie.')->roomId;
    $model = FakeModel::swap([]);

    Turns::run($a, $room, AssistantMode::Phone);
    $turns = Turns::all($a);
    $turn = end($turns);

    expect($model->prompts())->toBe([])
        ->and($turn->mode)->toBe('phone')
        ->and(receiptSent())->toBe([['template' => ReceiptConfirmationTemplate::NAME, 'key' => TurnKey::final($turn->id)]])
        ->and(Turns::handoffs($a))->toEqual([Turns::handoff($turn, 'reduced_mode', customerNotified: true)]);
});

it('převzatý tah po pádu dopadne stejně: jedno potvrzení příjmu, model se nezavolá', function () {
    $a = Companies::create('Hájek instalatérství');
    Subscriptions::payments();
    CompanyActions::run($a, SwitchReducedMode::enter(TrialEndReason::NAME));
    $model = FakeModel::swap([]);
    $room = (string) Rooms::sms($a, RECEIPT_PHONE, 'Dobrý den, kape mi baterie.')->roomId;
    Turns::breakInserts('proposals');

    expect(fn () => Turns::run($a, $room))->toThrow(TurnFailed::class);
    Turns::repairInserts();
    Turns::run($a, $room);
    $turns = Turns::all($a);
    $turn = end($turns);

    expect($model->prompts())->toBe([])
        ->and($turn->state)->toBe('done')
        ->and(receiptSent())->toBe([['template' => ReceiptConfirmationTemplate::NAME, 'key' => TurnKey::final($turn->id)]])
        ->and(Turns::handoffs($a))->toEqual([Turns::handoff($turn, 'reduced_mode', customerNotified: true)]);
});

it('tah řemeslníka v úsporném režimu se pojistky netýká: model se zavolá a zákazník nic nedostane', function () {
    $a = Companies::create('Hájek instalatérství');
    CompanyActions::run($a, SwitchReducedMode::enter(HardCapReason::NAME));
    $room = Rooms::receive($a, new IncomingMessage('phone', 'telnyx', (string) Str::uuid7(), 'Vzkaz z hovoru.', senderAddress: RECEIPT_PHONE))->roomId;
    $model = FakeModel::swap([Reply::withText('Poznamenáno.')]);

    Turns::run($a, (string) $room, AssistantMode::Tradesman);
    $turns = Turns::all($a);

    expect($model->prompts())->toHaveCount(1)
        ->and(end($turns)->mode)->toBe('tradesman')
        ->and(receiptSent())->toBe([])
        ->and(Turns::handoffs($a))->toBe([]);
});
