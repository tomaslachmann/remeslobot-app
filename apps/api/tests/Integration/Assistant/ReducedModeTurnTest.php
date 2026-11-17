<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\Replies\HandoffTemplate;
use App\Domain\Assistant\Replies\ReceiptConfirmationTemplate;
use App\Domain\Assistant\Skips\DailyTurnCap\DailyTurnCap;
use App\Domain\Assistant\TurnFailed;
use App\Domain\Company\Actions\SwitchReducedMode;
use App\Domain\Company\Company;
use App\Domain\Company\ReducedMode\Reasons\HardCap\HardCapReason;
use App\Domain\Company\ReducedMode\Reasons\PaymentFailed\PaymentFailedReason;
use App\Domain\Company\ReducedMode\Reasons\TrialEnd\TrialEndReason;
use App\Domain\Proposals\TurnKey;
use App\Domain\Rooms\IncomingMessage;
use App\Domain\Rooms\RoomCustomer;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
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
use Tests\Support\Users\NamedMembers;

/*
 * Zákazník v úsporném režimu a nad tvrdým stropem útraty (#1121, CONTEXT: Úsporný režim, návrh §1.6) přes šev tahu
 * s fake modelem: tah `customer` model nezavolá, zákazník dostane jen potvrzení příjmu (text zakladatele 16. 11. 2026)
 * pod klíčem zálohy a řemeslník předání, takže zpráva zákazníka se neztratí. Pod tvrdým stropem a mimo úsporný režim
 * běží tah s modelem; tah řemeslníka se pojistky netýká. Kurz 20 Kč/USD: 50 000 mikro-USD = 1 Kč.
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

/** @return list<array{template: string|null, key: string}> */
function receiptSent(): array
{
    return array_map(fn (array $sent) => ['template' => RecordingOutbound::template($sent['message']), 'key' => $sent['key']], RecordingOutbound::$sent);
}

it('v úsporném režimu s jakýmkoli důvodem: model se nezavolá, zákazník jen potvrzení příjmu a řemeslník předání', function (string $reason) {
    $a = Companies::create('Hájek instalatérství');
    CompanyActions::run($a, SwitchReducedMode::enter($reason));
    $model = FakeModel::swap([]);

    [$room, $turn] = receiptRun($a);

    expect($model->prompts())->toBe([])
        ->and($turn->state)->toBe('done')
        ->and($turn->error)->toBeNull()
        ->and(receiptSent())->toBe([['template' => ReceiptConfirmationTemplate::NAME, 'key' => TurnKey::final($turn->id)]])
        ->and(Turns::outbound($a, $room))->toHaveCount(1)
        ->and(Turns::outbound($a, $room)[0]['body'])->toEndWith(RECEIPT_TEXT)
        ->and(Turns::handoffs($a))->toEqual([Turns::handoff($turn, 'reduced_mode', customerNotified: true)]);
})->with([HardCapReason::NAME, TrialEndReason::NAME, PaymentFailedReason::NAME]);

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
    $a = Companies::create('Hájek instalatérství');
    CompanyActions::run($a, SwitchReducedMode::enter(HardCapReason::NAME));
    $room = (string) Rooms::sms($a, RECEIPT_PHONE, 'Dobrý den, kape mi baterie.')->roomId;
    Outbound::silent($a, (string) CompanyContext::run($a->id, fn () => RoomCustomer::of($room)));
    $model = FakeModel::swap([]);

    Turns::run($a, $room);

    expect($model->prompts())->toBe([])
        ->and(Turns::outbound($a, $room))->toHaveCount(1)
        ->and(Turns::outbound($a, $room)[0]['body'])->toEndWith(RECEIPT_TEXT);
});

it('nad denním stropem tahů rozhoduje strop: zákazník šablonu předání, ne potvrzení příjmu', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = (string) Rooms::sms($a, RECEIPT_PHONE, 'Dobrý den, kape mi baterie.')->roomId;
    $answered = CompanyContext::run($a->id, fn () => DB::table('room_messages')->where('room_id', $room)->value('id'));
    DB::connection(Connections::OWNER)->table('assistant_turns')->insert(array_map(fn () => [
        'id' => (string) Str::uuid7(), 'company_id' => $a->id, 'mode' => 'customer', 'subject_type' => 'room', 'subject_id' => $room,
        'trigger' => 'message', 'last_input_id' => $answered, 'agent_version' => 'test-1', 'state' => 'done',
    ], range(1, DailyTurnCap::PER_DAY)));
    CompanyActions::run($a, SwitchReducedMode::enter(HardCapReason::NAME));
    $model = FakeModel::swap([]);
    Rooms::sms($a, RECEIPT_PHONE, 'Haló?');

    Turns::run($a, $room);
    $turns = Turns::all($a);
    $turn = end($turns);

    expect($model->prompts())->toBe([])
        ->and(receiptSent())->toBe([['template' => HandoffTemplate::NAME, 'key' => TurnKey::final($turn->id)]])
        ->and(Turns::handoffs($a))->toEqual([Turns::handoff($turn, 'daily_turn_cap', customerNotified: true)]);
});

it('převzatý tah po pádu dopadne stejně: jedno potvrzení příjmu, model se nezavolá', function () {
    $a = Companies::create('Hájek instalatérství');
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
