<?php

use App\Domain\Company\Company;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\Outbound\Settings\InitiationWindow;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Outbound;
use Tests\Support\Outbound\ReminderTemplate;

/*
 * Okno a platnost podle obsahu zprávy (#36, review #186 kola 3 až 5). Připomínka termínu smí
 * odejít i o víkendu v běžných denních hodinách (zakladatel: „podle mě v normalnich hodinach
 * o vikendu poslat pripominku je ok“) a platí do lhůty na potvrzení: čeká nejdéle do ní a pak se
 * stáhne bez „Poslat i tak?“. Výslovně zakázaný víkend platí a Bára se řemeslníka zeptá hned při
 * zdržení (otázka samotná: WeekendRemindersTest). Pevná zeď 22:00–06:00 platí dál. Firma je v Praze;
 * 7. 11. 2026 je sobota, 3. 11. 2026 úterý, 26. 12. 2026 sobota a svátek.
 */

beforeEach(fn () => Outbound::registerTestModules());
afterEach(fn () => Outbound::resetClock());

/** Řemeslník má v okně Po–Pá 8–18 a víkend výslovně zakázaný. */
function forbiddenWeekend(): array
{
    return array_fill_keys([1, 2, 3, 4, 5], InitiationWindow::DAYTIME) + [6 => [], 7 => []];
}

/**
 * Změny stavu zprávy z logu firmy.
 *
 * @return list<array<string, mixed>>
 */
function statusChanges(Company $company, string $messageId): array
{
    return array_values(array_map(fn (array $event) => $event['payload'], array_filter(
        CompanyActions::events($company, 'room.message_status_changed'),
        fn (array $event) => $event['aggregate_id'] === $messageId,
    )));
}

/**
 * Zdržení, která zakládají otázku řemeslníkovi (payloady `room.message_held`).
 *
 * @return list<array<string, mixed>>
 */
function heldQuestions(Company $company): array
{
    return array_column(CompanyActions::events($company, 'room.message_held'), 'payload');
}

it('víkend v okně nenastavený: připomínka termínu v sobotu v 10:00 odejde hned, běžná zahajovaná zpráva počká do pondělí 8:00', function () {
    $a = Companies::create('Hájek podlahy');
    $reminder = Outbound::appointmentReminder('2026-11-07 12:00');
    Outbound::at('2026-11-07 10:00');
    $customer = Outbound::customer($a, 'sms');
    $sent = Outbound::queued($a, Outbound::send($a, $customer['room'], $reminder, InitiatedBy::Assistant));
    $waiting = Outbound::queued($a, Outbound::send($a, $customer['room'], new ReminderTemplate, InitiatedBy::Assistant));

    Outbound::dispatch('2026-11-07 10:01');

    expect($sent->held_until)->toBeNull()
        ->and(Outbound::message($a, $sent->id)->status)->toBe(OutboundStatus::Sent)
        ->and(Outbound::zulu($waiting->held_until))->toBe('2026-11-09 07:00')
        ->and(Outbound::message($a, $waiting->id)->status)->toBe(OutboundStatus::Queued)
        ->and(Outbound::sms())->toHaveCount(1);
});

it('připomínka termínu v sobotu ve 23:00 čeká na konec zdi a na denní hodiny, ne do pondělí', function () {
    $a = Companies::create('Hájek podlahy');
    $reminder = Outbound::appointmentReminder('2026-11-08 12:00');
    Outbound::at('2026-11-07 23:00');
    $customer = Outbound::customer($a, 'sms');
    $message = Outbound::queued($a, Outbound::send($a, $customer['room'], $reminder, InitiatedBy::Assistant));

    Outbound::dispatch('2026-11-08 08:00');

    expect(Outbound::zulu($message->held_until))->toBe('2026-11-08 07:00')
        ->and(Outbound::message($a, $message->id)->status)->toBe(OutboundStatus::Sent);
});

it('sobotu si řemeslník nastavil sám (9–12): připomínka v 8:30 počká do 9:00, jeho den platí, jak je', function () {
    $a = Companies::create('Hájek podlahy');
    Outbound::window($a, array_fill_keys([1, 2, 3, 4, 5], InitiationWindow::DAYTIME) + [6 => [['09:00', '12:00']]]);
    $reminder = Outbound::appointmentReminder('2026-11-07 12:00');
    Outbound::at('2026-11-07 08:30');
    $customer = Outbound::customer($a, 'sms');

    $message = Outbound::queued($a, Outbound::send($a, $customer['room'], $reminder, InitiatedBy::Assistant));

    expect(Outbound::zulu($message->held_until))->toBe('2026-11-07 08:00');
});

it('víkendový svátek: připomínka v sobotu 26. 12. počká do neděle 8:00', function () {
    $a = Companies::create('Hájek podlahy');
    $reminder = Outbound::appointmentReminder('2026-12-27 12:00');
    Outbound::at('2026-12-26 10:00');
    $customer = Outbound::customer($a, 'sms');

    $message = Outbound::queued($a, Outbound::send($a, $customer['room'], $reminder, InitiatedBy::Assistant));

    expect(Outbound::zulu($message->held_until))->toBe('2026-12-27 07:00');
});

it('lhůta připomínky padne před otevření okna: čeká jen do lhůty, pak se stáhne bez „Poslat i tak?“ a SMS neodejde', function () {
    $a = Companies::create('Hájek podlahy');
    $reminder = Outbound::appointmentReminder('2026-11-04 07:00');
    Outbound::at('2026-11-04 04:00');
    $customer = Outbound::customer($a, 'sms');
    $message = Outbound::queued($a, Outbound::send($a, $customer['room'], $reminder, InitiatedBy::Assistant));

    Outbound::dispatch('2026-11-04 06:59');
    $waiting = Outbound::message($a, $message->id)->status;
    Outbound::dispatch('2026-11-04 07:00');

    expect(Outbound::zulu($message->held_until))->toBe('2026-11-04 06:00')
        ->and($waiting)->toBe(OutboundStatus::Queued)
        ->and(Outbound::message($a, $message->id))->status->toBe(OutboundStatus::Withdrawn)->status_reason->toBe('past_valid_until')
        ->and(statusChanges($a, $message->id))->toHaveCount(1)
        ->and(statusChanges($a, $message->id)[0])->toMatchArray(['status' => 'withdrawn', 'reason' => 'past_valid_until', 'ask' => null])
        ->and(Outbound::sms())->toBe([]);
});

it('víkend výslovně zakázaný: připomínka o víkendu neodejde, Bára se zeptá hned při zdržení a ve lhůtě se zpráva stáhne', function () {
    $a = Companies::create('Hájek podlahy');
    Outbound::window($a, forbiddenWeekend());
    $reminder = Outbound::appointmentReminder('2026-11-07 12:00');
    Outbound::at('2026-11-07 10:00');
    $customer = Outbound::customer($a, 'sms');
    $message = Outbound::queued($a, Outbound::send($a, $customer['room'], $reminder, InitiatedBy::Assistant));
    $held = heldQuestions($a);

    Outbound::dispatch('2026-11-07 12:00');

    expect(Outbound::zulu($message->held_until))->toBe('2026-11-07 11:00')
        ->and($held)->toEqual([['room_id' => $customer['room'], 'attempt' => 1, 'ask' => 'weekend_reminders']])
        ->and(Outbound::message($a, $message->id))->status->toBe(OutboundStatus::Withdrawn)->status_reason->toBe('past_valid_until')
        ->and(statusChanges($a, $message->id)[0])->toMatchArray(['reason' => 'past_valid_until', 'ask' => null])
        ->and(Outbound::sms())->toBe([]);
});

it('víkend výslovně zakázaný a zprávu zdrží až převzetí (zařazená v pátek 17:59:30, okno na vrácení skončí po 18:00): Bára se zeptá při převzetí', function () {
    $a = Companies::create('Hájek podlahy');
    Outbound::window($a, forbiddenWeekend());
    $reminder = Outbound::appointmentReminder('2026-11-07 12:00');
    Outbound::at('2026-11-06 17:59:30');
    $customer = Outbound::customer($a, 'sms');
    $message = Outbound::queued($a, Outbound::send($a, $customer['room'], $reminder, InitiatedBy::Assistant));
    $atQueue = heldQuestions($a);

    Outbound::dispatch('2026-11-06 18:01');

    expect($message->held_until)->toBeNull()
        ->and($atQueue)->toBe([])
        ->and(Outbound::message($a, $message->id))->status->toBe(OutboundStatus::Queued)
        ->and(Outbound::zulu(Outbound::message($a, $message->id)->held_until))->toBe('2026-11-07 11:00')
        ->and(heldQuestions($a))->toEqual([['room_id' => $customer['room'], 'attempt' => 1, 'ask' => 'weekend_reminders']])
        ->and(Outbound::sms())->toBe([]);
});

it('víkend výslovně zakázaný, ale lhůta padla do zdi: stažení se na víkend neptá, širší okno by nepomohlo', function () {
    $a = Companies::create('Hájek podlahy');
    Outbound::window($a, forbiddenWeekend());
    $reminder = Outbound::appointmentReminder('2026-11-08 05:00');
    Outbound::at('2026-11-08 02:00');
    $customer = Outbound::customer($a, 'sms');
    $message = Outbound::queued($a, Outbound::send($a, $customer['room'], $reminder, InitiatedBy::Assistant));

    Outbound::dispatch('2026-11-08 05:00');

    expect(heldQuestions($a))->toBe([])
        ->and(statusChanges($a, $message->id)[0])->toMatchArray(['reason' => 'past_valid_until', 'ask' => null]);
});

it('„Piš zprávy do 9“ (dohoda initiation_window Po–Pá 9–18): zahajovaná zpráva v 8:30 čeká do 9:00', function () {
    $a = Companies::create('Hájek podlahy');
    Outbound::window($a, array_fill_keys([1, 2, 3, 4, 5], [['09:00', '18:00']]));
    Outbound::at('2026-11-03 08:30');
    $customer = Outbound::customer($a, 'sms');

    $message = Outbound::queued($a, Outbound::send($a, $customer['room'], new ReminderTemplate, InitiatedBy::Assistant));

    expect(Outbound::zulu($message->held_until))->toBe('2026-11-03 08:00')
        ->and(Outbound::message($a, $message->id)->status)->toBe(OutboundStatus::Queued);
});

it('dohoda o okně zeď 22–06 neposune: okno celý den, zahajovaná zpráva ve 23:00 čeká do 6:00', function () {
    $a = Companies::create('Hájek podlahy');
    Outbound::window($a, array_fill_keys([1, 2, 3, 4, 5, 6, 7], [['00:00', '24:00']]));
    Outbound::at('2026-11-03 23:00');
    $customer = Outbound::customer($a, 'sms');

    $message = Outbound::queued($a, Outbound::send($a, $customer['room'], new ReminderTemplate, InitiatedBy::Assistant));

    expect(Outbound::zulu($message->held_until))->toBe('2026-11-04 05:00');
});

it('řemeslník zahajování vypnul: připomínka termínu neodejde ani o víkendu', function () {
    $a = Companies::create('Hájek podlahy');
    $reminder = Outbound::appointmentReminder('2026-11-07 12:00');
    Outbound::window($a, []);
    Outbound::at('2026-11-07 10:00');
    $customer = Outbound::customer($a, 'sms');

    $result = Outbound::send($a, $customer['room'], $reminder, InitiatedBy::Assistant);

    expect($result->ok())->toBeFalse()
        ->and($result->data['code'] ?? null)->toBe('initiation_closed');
});
