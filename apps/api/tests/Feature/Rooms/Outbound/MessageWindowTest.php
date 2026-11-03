<?php

use App\Domain\Appointments\Reminders\ReminderTemplate as AppointmentReminder;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Support\Time\TimeRange;
use App\Support\Time\Timezone;
use Carbon\CarbonImmutable;
use Tests\Support\CompanyActions;
use Tests\Support\Firmy;
use Tests\Support\Outbound;
use Tests\Support\Outbound\ReminderTemplate;

/*
 * Okno a platnost podle obsahu zprávy (#36, review #186 kolo 3, S-1). Připomínka termínu smí
 * odejít i o víkendu v běžných denních hodinách (zakladatel: „podle mě v normalnich hodinach
 * o vikendu poslat pripominku je ok“) a platí do lhůty na potvrzení: když do ní odejít nemůže,
 * stáhne se bez otázky (rozhodnutí manažera). Pevná zeď 22:00–06:00 platí dál. Firma je
 * v Praze, 7. 11. 2026 je sobota, 3. 11. 2026 úterý.
 */

beforeEach(fn () => Outbound::registerTestModules());
afterEach(fn () => Outbound::resetClock());

/** Připomínka termínu v pondělí 9. 11. v 9:00 s lhůtou na potvrzení `$validUntil` (čas firmy). */
function appointmentReminder(string $validUntil): AppointmentReminder
{
    $start = CarbonImmutable::parse('2026-11-09 09:00', 'Europe/Prague');

    return new AppointmentReminder(new TimeRange($start, $start->addHour()), Timezone::fromName('Europe/Prague'), CarbonImmutable::parse($validUntil, 'Europe/Prague'));
}

it('připomínka termínu v sobotu v 10:00 odejde hned, běžná zahajovaná zpráva počká do pondělí 8:00', function () {
    $a = Firmy::vytvor('Hájek podlahy');
    $reminder = appointmentReminder('2026-11-07 12:00');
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
    $a = Firmy::vytvor('Hájek podlahy');
    $reminder = appointmentReminder('2026-11-08 12:00');
    Outbound::at('2026-11-07 23:00');
    $customer = Outbound::customer($a, 'sms');
    $message = Outbound::queued($a, Outbound::send($a, $customer['room'], $reminder, InitiatedBy::Assistant));

    Outbound::dispatch('2026-11-08 08:00');

    expect(Outbound::zulu($message->held_until))->toBe('2026-11-08 07:00')
        ->and(Outbound::message($a, $message->id)->status)->toBe(OutboundStatus::Sent);
});

it('lhůta připomínky padne před otevření okna: připomínka se neodešle a stáhne se bez otázky', function () {
    $a = Firmy::vytvor('Hájek podlahy');
    $reminder = appointmentReminder('2026-11-04 07:00');
    Outbound::at('2026-11-04 04:00');
    $customer = Outbound::customer($a, 'sms');
    $message = Outbound::queued($a, Outbound::send($a, $customer['room'], $reminder, InitiatedBy::Assistant));

    Outbound::dispatch('2026-11-04 08:00');
    $changes = array_values(array_filter(CompanyActions::events($a, 'room.message_status_changed'), fn (array $event) => $event['aggregate_id'] === $message->id));

    expect(Outbound::zulu($message->held_until))->toBe('2026-11-04 07:00')
        ->and(Outbound::message($a, $message->id))->status->toBe(OutboundStatus::Withdrawn)->status_reason->toBe('expired')
        ->and(array_column($changes, 'payload'))->toHaveCount(1)
        ->and($changes[0]['payload'])->toMatchArray(['status' => 'withdrawn', 'reason' => 'expired', 'ask' => null])
        ->and(Outbound::sms())->toBe([]);
});

it('řemeslník zahajování vypnul: připomínka termínu neodejde ani o víkendu', function () {
    $a = Firmy::vytvor('Hájek podlahy');
    $reminder = appointmentReminder('2026-11-07 12:00');
    Outbound::window($a, []);
    Outbound::at('2026-11-07 10:00');
    $customer = Outbound::customer($a, 'sms');

    $result = Outbound::send($a, $customer['room'], $reminder, InitiatedBy::Assistant);

    expect($result->ok())->toBeFalse()
        ->and($result->data['code'] ?? null)->toBe('initiation_closed');
});
