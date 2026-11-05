<?php

use App\Domain\Assistant\Replies\HandoffTemplate;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\OutboundStatus;
use Tests\Support\Companies;
use Tests\Support\Outbound;
use Tests\Support\Outbound\PaidRecheck;
use Tests\Support\Outbound\ReminderTemplate;
use Tests\Support\Outbound\TestTransport;
use Tests\Support\Rooms;

/*
 * Tiché hodiny a pevná zeď 22:00–06:00 (#36, tabulka testů schválená zakladatelem 3. 11. 2026).
 * Drží jen zprávy, které parťák zahajuje (`initiated_by = assistant`). Firma je v Praze,
 * 3. 11. 2026 je úterý.
 */

beforeEach(fn () => Outbound::registerTestModules());
afterEach(fn () => Outbound::resetClock());

it('parťák zahajuje zprávu ve 20:00: čeká do 8:00 dalšího pracovního dne, pak odejde', function () {
    $a = Companies::create('Hájek podlahy');
    Outbound::at('2026-11-03 20:00');
    $message = Outbound::initiated($a);

    Outbound::dispatch('2026-11-04 07:59');
    $waiting = Outbound::message($a, $message->id);
    Outbound::dispatch('2026-11-04 08:00');

    expect(Outbound::zulu($message->held_until))->toBe('2026-11-04 07:00')
        ->and($waiting->status)->toBe(OutboundStatus::Queued)
        ->and(Outbound::message($a, $message->id)->status)->toBe(OutboundStatus::Sent)
        ->and(Outbound::sms())->toHaveCount(1)
        ->and(Outbound::sms()[0]['phone'])->toBe('+420731000111');
});

it('řemeslník píše sám ve 20:00: odejde hned po okně na vrácení, tiché hodiny platí pro parťáka', function () {
    $a = Companies::create('Hájek podlahy');
    Outbound::at('2026-11-03 20:00');
    $customer = Outbound::customer($a, 'sms');
    $message = Outbound::queued($a, Outbound::send($a, $customer['room'], new ReminderTemplate, InitiatedBy::Tradesman));

    Outbound::dispatch('2026-11-03 20:01');

    expect($message->held_until)->toBeNull()
        ->and(Outbound::message($a, $message->id)->status)->toBe(OutboundStatus::Sent);
});

// „Hovor ve 20:00: Bára odpoví“: ReplyChannelTest (šev spoken_in_call pro #45).

it('odpověď do výlohy odejde hned i v noci, pevná zeď platí jen pro zahajované zprávy', function (string $local) {
    $a = Companies::create('Hájek podlahy');
    Outbound::at($local);
    $customer = Outbound::customer($a);
    $message = Outbound::queued($a, Outbound::send($a, $customer['room'], new HandoffTemplate, InitiatedBy::Reply, $customer['input']));

    expect($message->held_until)->toBeNull()
        ->and(Outbound::message($a, $message->id)->status)->toBe(OutboundStatus::Sent);
})->with(['výloha ve 21:00' => '2026-11-03 21:00', 'výloha ve 23:00' => '2026-11-03 23:00']);

it('parťák zahajuje zprávu ve státní svátek v pracovní den v 10:00: čeká do 8:00 dalšího pracovního dne, který není svátek', function () {
    $a = Companies::create('Hájek podlahy');
    Outbound::at('2026-11-17 10:00');

    expect(Outbound::zulu(Outbound::initiated($a)->held_until))->toBe('2026-11-18 07:00');
});

it('řemeslník si nastavil okno od 9, parťák zahajuje zprávu v 8:30: čeká, až okno začne', function () {
    $a = Companies::create('Hájek podlahy');
    $weekday = [['09:00', '18:00']];
    Outbound::window($a, [1 => $weekday, 2 => $weekday, 3 => $weekday, 4 => $weekday, 5 => $weekday]);
    Outbound::at('2026-11-03 08:30');

    expect(Outbound::zulu(Outbound::initiated($a)->held_until))->toBe('2026-11-03 08:00');
});

it('řemeslník si nastavil psaní do 23, parťák zahajuje zprávu ve 22:30: čeká na konec pevné zdi v 6:00, pak podle okna', function (string $from, string $expected) {
    $a = Companies::create('Hájek podlahy');
    Outbound::window($a, array_fill(1, 7, [[$from, '23:00']]));
    Outbound::at('2026-11-03 22:30');

    expect(Outbound::zulu(Outbound::initiated($a)->held_until))->toBe($expected);
})->with([
    'okno od 5:00, rozhoduje zeď' => ['05:00', '2026-11-04 05:00'],
    'okno od 7:00, rozhoduje okno' => ['07:00', '2026-11-04 06:00'],
]);

// Stopu v deníku zapisuje konzument logu: tests/Integration/Rooms/Outbound/MessageStepsTest.php.
it('zpráva držená tichými hodinami, zákazník mezitím napsal: před odesláním se přeověří a neodejde', function () {
    $a = Companies::create('Hájek podlahy');
    Outbound::at('2026-11-03 20:00');
    $customer = Outbound::customer($a, 'sms');
    $message = Outbound::queued($a, Outbound::send($a, $customer['room'], new ReminderTemplate, InitiatedBy::Assistant));
    Outbound::at('2026-11-03 21:00');
    Rooms::sms($a, '+420731000111', 'Už jsem to vyřešil.');

    Outbound::dispatch('2026-11-04 08:00');

    expect(Outbound::message($a, $message->id))->status->toBe(OutboundStatus::Withdrawn)->status_reason->toBe('customer_wrote')
        ->and(Outbound::sms())->toBe([]);
});

it('zpráva držená tichými hodinami, zákazník mezitím zaplatil: přeověření z jiného modulu ji zastaví bez změny dispečera', function () {
    $a = Companies::create('Hájek podlahy');
    Outbound::at('2026-11-03 20:00');
    $message = Outbound::initiated($a);
    PaidRecheck::$paid = [$message->id];

    Outbound::dispatch('2026-11-04 08:00');

    expect(Outbound::message($a, $message->id))->status->toBe(OutboundStatus::Withdrawn)->status_reason->toBe('test_paid')
        ->and(Outbound::sms())->toBe([]);
});

it('odpověď ani zpráva na pokyn řemeslníka se před odesláním nepřeověřuje: odejde, i když zákazník mezitím napsal', function (InitiatedBy $initiatedBy) {
    $a = Companies::create('Hájek podlahy');
    Outbound::at('2026-11-03 10:00');
    $customer = Outbound::customer($a, 'sms');
    $message = Outbound::queued($a, Outbound::send($a, $customer['room'], new ReminderTemplate, $initiatedBy));
    Rooms::sms($a, '+420731000111', 'A ještě jedna věc.');

    Outbound::dispatch('2026-11-03 10:01');

    expect(Outbound::message($a, $message->id)->status)->toBe(OutboundStatus::Sent);
})->with([InitiatedBy::Reply, InitiatedBy::Tradesman]);

it('zpráva zařazená těsně před zdí 22:00 se při převzetí podrží: posun held_until zvedne verzi zprávy', function () {
    $a = Companies::create('Hájek podlahy');
    Outbound::window($a, array_fill(1, 7, [['06:00', '23:00']]));
    Outbound::at('2026-11-03 21:59:30');
    $message = Outbound::initiated($a);

    Outbound::dispatch('2026-11-03 22:00:31');

    expect(Outbound::message($a, $message->id))->status->toBe(OutboundStatus::Queued)->version->toBe($message->version + 1)
        ->and(Outbound::zulu(Outbound::message($a, $message->id)->held_until))->toBe('2026-11-04 05:00')
        ->and(Outbound::sms())->toBe([]);
});

it('zahajovaný e-mail v pátek večer počká na pondělí 8:00 a odejde sám: stáří se měří od konce tichých hodin', function () {
    $a = Companies::create('Hájek podlahy');
    Outbound::at('2026-11-06 19:00');
    $message = Outbound::initiated($a, 'email');

    Outbound::dispatch('2026-11-09 08:00');

    expect(Outbound::zulu($message->held_until))->toBe('2026-11-09 07:00')
        ->and(Outbound::message($a, $message->id)->status)->toBe(OutboundStatus::Sent)
        ->and(TestTransport::$sent)->toHaveCount(1)
        ->and(Outbound::proposals($a))->toBe([]);
});
