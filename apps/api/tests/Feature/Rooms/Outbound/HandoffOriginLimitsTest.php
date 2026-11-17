<?php

use App\Domain\Assistant\Replies\HandoffTemplate;
use App\Domain\Assistant\Replies\ReplyPendingTemplate;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\Limits\Initiated\InitiatedLimit;
use App\Domain\Rooms\Outbound\Origins\MessageOrigin;
use App\Domain\Rooms\Outbound\Origins\MessageOrigins;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\Outbound\Templates\MessageTemplate;
use App\Domain\Rooms\RoomMessage;
use App\Support\Tenancy\CompanyContext;
use Tests\Support\Companies;
use Tests\Support\Outbound;
use Tests\Support\Outbound\ReminderTemplate;
use Tests\Support\Rooms;

/*
 * Vlastní původ šablon, které tah posílá místo odpovědi (`handoff` a `reply_pending`, #529), neoslabí kontroly
 * odesílání ani limity, které šablony měly s původem `reply`: odejde hned i v tichých hodinách a za zdí, před odesláním se nepřeověří, do stropu
 * zahajovaných zpráv se nepočítá a strop pro zprávy parťáka platí dál. Liší se jen tím, že zprávy zákazníka
 * nekryje. Firma je v Praze, 3. 11. 2026 je úterý (jako `QuietHoursTest` a `InitiatedLimitTest`).
 */

beforeEach(fn () => Outbound::registerTestModules());

dataset('turn template origins', [
    'šablona předání' => [new HandoffTemplate, InitiatedBy::Handoff],
    '„ověřím a ozvu se“' => [new ReplyPendingTemplate, InitiatedBy::ReplyPending],
]);
afterEach(fn () => Outbound::resetClock());

/** @return array{held: bool, limited: bool, rechecked: bool, greets: bool, answers: bool} co původ o zprávě říká */
function originFlags(MessageOrigin $origin): array
{
    return ['held' => $origin->heldByQuietHours(), 'limited' => $origin->countsTowardLimit(), 'rechecked' => $origin->rechecked(), 'greets' => $origin->greets(), 'answers' => $origin->answersCustomer()];
}

it('šablona místo odpovědi nese stejné hranice odesílání jako reply, jen zprávy zákazníka nekryje', function (InitiatedBy $origin) {
    $origins = app(MessageOrigins::class);

    expect(originFlags($origins->of($origin)))->toBe([...originFlags($origins->of(InitiatedBy::Reply)), 'answers' => false])
        ->and(originFlags($origins->of(InitiatedBy::Reply))['answers'])->toBeTrue();
})->with(['šablona předání' => InitiatedBy::Handoff, '„ověřím a ozvu se“' => InitiatedBy::ReplyPending]);

it('registr: odpovědí jsou jen reply a tradesman, do stropu se počítá jen assistant', function () {
    $origins = app(MessageOrigins::class);

    expect($origins->answering())->toEqualCanonicalizing([InitiatedBy::Reply->value, InitiatedBy::Tradesman->value])
        ->and($origins->limited())->toBe([InitiatedBy::Assistant->value]);
});

it('šablona, kterou tah neposílá (připomínka), původ odpovědi tahu nemá a v rozhovoru neodpovídá; šablona tahu ano', function () {
    expect((new ReminderTemplate)->turnOrigin())->toBeNull()
        ->and((new ReminderTemplate)->partOfConversation())->toBeFalse()
        ->and((new HandoffTemplate)->turnOrigin())->toBe(InitiatedBy::Handoff)
        ->and((new HandoffTemplate)->partOfConversation())->toBeTrue()
        ->and((new ReplyPendingTemplate)->turnOrigin())->toBe(InitiatedBy::ReplyPending)
        ->and((new ReplyPendingTemplate)->partOfConversation())->toBeTrue();
});

it('šablona místo odpovědi odejde hned i v noci a v tichých hodinách, zeď ji nedrží', function (string $channel, string $local, string $dispatch, MessageTemplate $template, InitiatedBy $origin) {
    $a = Companies::create('Hájek podlahy');
    Outbound::at($local);
    $customer = Outbound::customer($a, $channel);
    $message = Outbound::queued($a, Outbound::send($a, $customer['room'], $template, $origin, $customer['input']));

    Outbound::dispatch($dispatch);

    expect($message->initiated_by)->toBe($origin)
        ->and($message->held_until)->toBeNull()
        ->and(Outbound::message($a, $message->id)->status)->toBe(OutboundStatus::Sent);
})->with([
    'výloha ve 23:00' => ['storefront', '2026-11-03 23:00', '2026-11-03 23:00'],
    'SMS ve 20:00 po okně na vrácení' => ['sms', '2026-11-03 20:00', '2026-11-03 20:01'],
])->with('turn template origins');

it('šablona místo odpovědi se před odesláním nepřeověřuje: odejde, i když zákazník mezitím napsal', function (MessageTemplate $template, InitiatedBy $origin) {
    $a = Companies::create('Hájek podlahy');
    Outbound::at('2026-11-03 10:00');
    $customer = Outbound::customer($a, 'sms');
    $message = Outbound::queued($a, Outbound::send($a, $customer['room'], $template, $origin, $customer['input']));
    Rooms::sms($a, '+420731000111', 'A ještě jedna věc.');

    Outbound::dispatch('2026-11-03 10:01');

    expect(Outbound::message($a, $message->id)->status)->toBe(OutboundStatus::Sent);
})->with('turn template origins');

it('čtyři šablony místo odpovědi za den se do stropu nepočítají a strop parťáka platí dál', function (MessageTemplate $template, InitiatedBy $origin) {
    $a = Companies::create('Hájek podlahy');
    Outbound::at('2026-11-03 10:00');
    $customer = Outbound::customer($a);
    foreach (range(1, 4) as $ignored) {
        Outbound::send($a, $customer['room'], $template, $origin, Outbound::write($a, $customer));
    }
    foreach (range(1, 4) as $ignored) {
        Outbound::send($a, $customer['room'], new ReminderTemplate, InitiatedBy::Assistant);
    }

    Outbound::dispatch('2026-11-03 10:01');
    $statuses = array_map(fn (RoomMessage $message) => $message->initiated_by?->value.':'.$message->status?->value.($message->status_reason === null ? '' : ":{$message->status_reason}"), Outbound::outgoing($a, $customer['room']));

    expect($statuses)->toBe([
        ...array_fill(0, 4, "{$origin->value}:sent"),
        ...array_fill(0, 3, 'assistant:sent'),
        'assistant:withdrawn:'.InitiatedLimit::NAME,
    ])->and(CompanyContext::run($a->id, fn () => app(InitiatedLimit::class)->sentOn($customer['room'], '2026-11-03')))->toBe(3);
})->with('turn template origins');
