<?php

use App\Domain\Assistant\Replies\HandoffTemplate;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\RoomMessage;
use Tests\Support\Companies;
use Tests\Support\Outbound;

/*
 * Oznámení AI (ADR 0033) přes skutečného dispečera (`ClaimMessage`): první zpráva parťáka
 * v každém kanálu místnosti začíná oznámením, i když v jiném kanálu už zákazníkovi něco došlo.
 * Eval ho nehlídá (#174): text modelu zákazník nedostane, oznámení přidává kód.
 */

beforeEach(fn () => Outbound::registerTestModules());
afterEach(fn () => Outbound::resetClock());

const DISCLOSED_HANDOFF = 'Dobrý den, jsem Bára, AI asistentka řemeslníka. Tohle vám řekne řemeslník sám, napíšu mu to.';

const PLAIN_HANDOFF = 'Tohle vám řekne řemeslník sám, napíšu mu to.';

it('po doručené SMS nese oznámení AI první e-mail, další e-mail už ne', function () {
    $a = Companies::create('Hájek podlahy');
    Outbound::at('2026-11-03 10:00');
    $customer = Outbound::customer($a, 'sms');
    $reply = fn (string $input) => Outbound::queued($a, Outbound::send($a, $customer['room'], new HandoffTemplate, InitiatedBy::Reply, $input));

    $sms = $reply($customer['input']);
    Outbound::dispatch('2026-11-03 10:02');
    $firstEmail = $reply(Outbound::write($a, $customer, 'email'));
    Outbound::dispatch('2026-11-03 10:04');
    $secondEmail = $reply(Outbound::write($a, $customer, 'email'));
    Outbound::dispatch('2026-11-03 10:06');

    $sent = fn (RoomMessage $message) => Outbound::message($a, $message->id);
    expect(array_map(fn (RoomMessage $message) => [$message->channel, $message->status, $message->ai_disclosure, $message->body], array_map($sent, [$sms, $firstEmail, $secondEmail])))->toBe([
        ['sms', OutboundStatus::Sent, true, DISCLOSED_HANDOFF],
        ['email', OutboundStatus::Sent, true, DISCLOSED_HANDOFF],
        ['email', OutboundStatus::Sent, false, PLAIN_HANDOFF],
    ]);
});

it('první připomínka termínu pozdraví jen představením, ne ještě svým textem', function () {
    $a = Companies::create('Hájek podlahy');
    Outbound::at('2026-11-03 10:00');
    $customer = Outbound::customer($a, 'sms');

    $reminder = Outbound::queued($a, Outbound::send($a, $customer['room'], Outbound::appointmentReminder('2026-11-05 12:00'), InitiatedBy::Assistant));
    Outbound::dispatch('2026-11-03 10:02');

    expect(Outbound::message($a, $reminder->id))
        ->status->toBe(OutboundStatus::Sent)
        ->ai_disclosure->toBeTrue()
        ->body->toStartWith('Dobrý den, jsem Bára, AI asistentka řemeslníka. Připomínám nabídnutý termín ')
        ->and(substr_count(Outbound::message($a, $reminder->id)->body, 'Dobrý den'))->toBe(1);
});

it('připomínka bez představení začíná nové téma pozdravem, odpověď v rozhovoru ho nedostane', function () {
    $a = Companies::create('Hájek podlahy');
    Outbound::at('2026-11-03 10:00');
    $customer = Outbound::customer($a, 'sms');
    $first = Outbound::queued($a, Outbound::send($a, $customer['room'], new HandoffTemplate, InitiatedBy::Reply, $customer['input']));
    Outbound::dispatch('2026-11-03 10:02');
    $reply = Outbound::queued($a, Outbound::send($a, $customer['room'], new HandoffTemplate, InitiatedBy::Reply, $customer['input']));
    $reminder = Outbound::queued($a, Outbound::send($a, $customer['room'], Outbound::appointmentReminder('2026-11-05 12:00'), InitiatedBy::Assistant));

    Outbound::dispatch('2026-11-03 10:04');

    expect(Outbound::message($a, $first->id)->ai_disclosure)->toBeTrue()
        ->and(Outbound::message($a, $reply->id)->body)->toBe(PLAIN_HANDOFF)
        ->and(Outbound::message($a, $reminder->id))
        ->status->toBe(OutboundStatus::Sent)
        ->ai_disclosure->toBeFalse()
        ->body->toBe('Dobrý den. Připomínám nabídnutý termín pondělí 9. 11. v 9:00. Hodí se vám? Potvrďte ho prosím, ať ho můžu držet.');
});
