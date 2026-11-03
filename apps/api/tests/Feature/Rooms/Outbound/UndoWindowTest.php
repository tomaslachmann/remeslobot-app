<?php

use App\Domain\Actions\Actor;
use App\Domain\Actions\Outcome;
use App\Domain\Assistant\Replies\HandoffTemplate;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\OutboundStatus;
use Tests\Support\Firmy;
use Tests\Support\Outbound;
use Tests\Support\Outbound\ReminderTemplate;
use Tests\Support\Outbound\TestTransport;

/*
 * Okno na vrácení (ADR 0038, 0041; #36 bod 1: 1 minuta): mají ho jen mail a SMS, i u odpovědi;
 * výloha a hovor ne.
 */

beforeEach(fn () => Outbound::registerTestModules());
afterEach(fn () => Outbound::resetClock());

it('zpráva mailem nebo SMS má dispatch_after teď + 1 minuta, ať je původ jakýkoli', function (string $channel, InitiatedBy $initiatedBy) {
    $a = Firmy::vytvor('Hájek podlahy');
    $now = Outbound::at('2026-11-03 10:00:00');
    $customer = Outbound::customer($a, $channel);
    $message = Outbound::queued($a, Outbound::send($a, $customer['room'], new ReminderTemplate, $initiatedBy));

    expect($message->dispatch_after?->equalTo($now->addMinute()))->toBeTrue()
        ->and($message->status)->toBe(OutboundStatus::Queued);
})->with(['sms', 'email'])->with(InitiatedBy::cases());

it('zpráva do výlohy nemá okno na vrácení: odejde hned', function () {
    $a = Firmy::vytvor('Hájek podlahy');
    $now = Outbound::at('2026-11-03 10:00:00');
    $customer = Outbound::customer($a);
    $message = Outbound::queued($a, Outbound::send($a, $customer['room'], new HandoffTemplate, InitiatedBy::Reply, $customer['input']));

    expect($message->dispatch_after?->equalTo($now))->toBeTrue()
        ->and(Outbound::message($a, $message->id)->status)->toBe(OutboundStatus::Sent)
        ->and(Outbound::undo($a, $message->id)->data['code'] ?? null)->toBe('already_dispatched');
});

it('řemeslník ťukne Vrátit před dispatch_after: zpráva se neodešle, stav vráceno', function () {
    $a = Firmy::vytvor('Hájek podlahy');
    Outbound::at('2026-11-03 10:00:00');
    $customer = Outbound::customer($a, 'email');
    $message = Outbound::queued($a, Outbound::send($a, $customer['room'], new HandoffTemplate, InitiatedBy::Reply, $customer['input']));

    Outbound::at('2026-11-03 10:00:59');
    $undone = Outbound::undo($a, $message->id);
    Outbound::dispatch('2026-11-03 10:02');

    expect($undone->ok())->toBeTrue()
        ->and(Outbound::message($a, $message->id)->status)->toBe(OutboundStatus::Undone)
        ->and(TestTransport::$sent)->toBe([]);
});

it('po odeslání už vrátit nejde', function () {
    $a = Firmy::vytvor('Hájek podlahy');
    Outbound::at('2026-11-03 10:00');
    $customer = Outbound::customer($a, 'sms');
    $message = Outbound::queued($a, Outbound::send($a, $customer['room'], new HandoffTemplate, InitiatedBy::Reply, $customer['input']));
    Outbound::dispatch('2026-11-03 10:01');

    $result = Outbound::undo($a, $message->id);

    expect($result->outcome)->toBe(Outcome::Rejected)
        ->and($result->data)->toMatchArray(['code' => 'already_dispatched', 'status' => 'sent'])
        ->and(Outbound::message($a, $message->id)->status)->toBe(OutboundStatus::Sent);
});

it('vrátit zprávu smí jen řemeslník, parťák ne', function () {
    $a = Firmy::vytvor('Hájek podlahy');
    Outbound::at('2026-11-03 10:00');
    $message = Outbound::initiated($a);

    expect(Outbound::undo($a, $message->id, Actor::assistant($a->id))->data['code'] ?? null)->toBe('tradesman_only')
        ->and(Outbound::message($a, $message->id)->status)->toBe(OutboundStatus::Queued);
});

it('první zpráva parťáka v kanálu nese oznámení AI; vrácená zpráva se nepočítá, oznámení ponese další', function () {
    $a = Firmy::vytvor('Hájek podlahy');
    Outbound::at('2026-11-03 10:00');
    $customer = Outbound::customer($a, 'sms');
    $send = fn (string $input) => Outbound::queued($a, Outbound::send($a, $customer['room'], new HandoffTemplate, InitiatedBy::Reply, $input));
    $first = $send($customer['input']);
    Outbound::undo($a, $first->id);
    $second = $send(Outbound::write($a, $customer, 'sms'));
    $third = $send(Outbound::write($a, $customer, 'sms'));

    expect($first->body)->toStartWith('Dobrý den, jsem Bára, AI asistentka řemeslníka.')
        ->and($second->body)->toStartWith('Dobrý den, jsem Bára, AI asistentka řemeslníka.')
        ->and($third->body)->toBe('Tohle vám řekne řemeslník sám, napíšu mu to.');
});
