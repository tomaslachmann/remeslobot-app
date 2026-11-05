<?php

use App\Domain\Actions\Actor;
use App\Domain\Actions\Outcome;
use App\Domain\Assistant\Replies\HandoffTemplate;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\OutboundStatus;
use Tests\Support\Companies;
use Tests\Support\Outbound;
use Tests\Support\Outbound\PaidRecheck;
use Tests\Support\Outbound\ReminderTemplate;
use Tests\Support\Outbound\TestTransport;

/*
 * Okno na vrácení (ADR 0038, 0041; #36 bod 1: 1 minuta): mají ho jen mail a SMS, i u odpovědi;
 * výloha a hovor ne.
 */

beforeEach(fn () => Outbound::registerTestModules());
afterEach(fn () => Outbound::resetClock());

it('zpráva mailem nebo SMS má dispatch_after teď + 1 minuta, ať je původ jakýkoli', function (string $channel, InitiatedBy $initiatedBy) {
    $a = Companies::create('Hájek podlahy');
    $now = Outbound::at('2026-11-03 10:00:00');
    $customer = Outbound::customer($a, $channel);
    $message = Outbound::queued($a, Outbound::send($a, $customer['room'], new ReminderTemplate, $initiatedBy));

    expect($message->dispatch_after?->equalTo($now->addMinute()))->toBeTrue()
        ->and($message->status)->toBe(OutboundStatus::Queued);
})->with(['sms', 'email'])->with(InitiatedBy::cases());

it('zpráva do výlohy nemá okno na vrácení: odejde hned', function () {
    $a = Companies::create('Hájek podlahy');
    $now = Outbound::at('2026-11-03 10:00:00');
    $customer = Outbound::customer($a);
    $message = Outbound::queued($a, Outbound::send($a, $customer['room'], new HandoffTemplate, InitiatedBy::Reply, $customer['input']));

    expect($message->dispatch_after?->equalTo($now))->toBeTrue()
        ->and(Outbound::message($a, $message->id)->status)->toBe(OutboundStatus::Sent)
        ->and(Outbound::undo($a, $message->id)->data['code'] ?? null)->toBe('already_dispatched');
});

it('řemeslník ťukne Vrátit před dispatch_after: zpráva se neodešle, stav vráceno', function () {
    $a = Companies::create('Hájek podlahy');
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
    $a = Companies::create('Hájek podlahy');
    Outbound::at('2026-11-03 10:00');
    $customer = Outbound::customer($a, 'sms');
    $message = Outbound::queued($a, Outbound::send($a, $customer['room'], new HandoffTemplate, InitiatedBy::Reply, $customer['input']));
    Outbound::dispatch('2026-11-03 10:01');

    $result = Outbound::undo($a, $message->id);

    expect($result->outcome)->toBe(Outcome::Rejected)
        ->and($result->data)->toMatchArray(['code' => 'already_dispatched', 'status' => 'sent'])
        ->and(Outbound::message($a, $message->id)->status)->toBe(OutboundStatus::Sent);
});

it('vrátit zprávu smí řemeslník nebo parťák za něj; parťák v rozhovoru se zákazníkem ani systém ne', function () {
    $a = Companies::create('Hájek podlahy');
    Outbound::at('2026-11-03 10:00');
    $message = Outbound::initiated($a);

    expect(Outbound::undo($a, $message->id, Actor::assistant($a->id))->data['code'] ?? null)->toBe('forbidden_for_customer')
        ->and(Outbound::undo($a, $message->id, Actor::system($a->id))->data['code'] ?? null)->toBe('tradesman_only')
        ->and(Outbound::message($a, $message->id)->status)->toBe(OutboundStatus::Queued)
        ->and(Outbound::undo($a, $message->id, Actor::assistantFor($a->id, (string) Outbound::tradesman($a)->id))->ok())->toBeTrue()
        ->and(Outbound::message($a, $message->id)->status)->toBe(OutboundStatus::Undone);
});

it('vrácenou zprávu jde vrátit znovu (dvojí ťuknutí) beze změny; staženou vrátit nejde', function () {
    $a = Companies::create('Hájek podlahy');
    Outbound::at('2026-11-03 10:00');
    $customer = Outbound::customer($a, 'sms');
    $undone = Outbound::queued($a, Outbound::send($a, $customer['room'], new ReminderTemplate, InitiatedBy::Assistant));
    $withdrawn = Outbound::queued($a, Outbound::send($a, $customer['room'], new ReminderTemplate, InitiatedBy::Assistant));
    Outbound::undo($a, $undone->id);
    PaidRecheck::$paid = [$withdrawn->id];
    Outbound::dispatch('2026-11-03 10:01');
    $version = Outbound::message($a, $undone->id)->version;

    $again = Outbound::undo($a, $undone->id);
    $late = Outbound::undo($a, $withdrawn->id);

    expect($again->ok())->toBeTrue()
        ->and(Outbound::message($a, $undone->id))->status->toBe(OutboundStatus::Undone)->version->toBe($version)
        ->and($late->outcome)->toBe(Outcome::Rejected)
        ->and($late->data)->toMatchArray(['code' => 'not_queued', 'status' => 'withdrawn']);
});

it('oznámení AI rozhoduje dispečer při převzetí: zpráva zařazená před vrácením první zprávy ho ponese (ADR 0033)', function () {
    $a = Companies::create('Hájek podlahy');
    Outbound::at('2026-11-03 10:00');
    $customer = Outbound::customer($a, 'sms');
    $send = fn (string $input) => Outbound::queued($a, Outbound::send($a, $customer['room'], new HandoffTemplate, InitiatedBy::Reply, $input));
    $first = $send($customer['input']);
    $second = $send(Outbound::write($a, $customer, 'sms'));
    Outbound::undo($a, $first->id);

    Outbound::dispatch('2026-11-03 10:02');
    $third = $send(Outbound::write($a, $customer, 'sms'));
    Outbound::dispatch('2026-11-03 10:04');

    expect($second->body)->toBe('Tohle vám řekne řemeslník sám, napíšu mu to.')
        ->and(Outbound::message($a, $second->id))->body->toStartWith('Dobrý den, jsem Bára, AI asistentka řemeslníka.')->ai_disclosure->toBeTrue()
        ->and(Outbound::message($a, $third->id))->body->toBe('Tohle vám řekne řemeslník sám, napíšu mu to.')->ai_disclosure->toBeFalse()
        ->and(array_column(Outbound::sms(), 'text'))->toBe([
            'Dobrý den, jsem Bára, AI asistentka řemeslníka. Tohle vám řekne řemeslník sám, napíšu mu to.',
            'Tohle vám řekne řemeslník sám, napíšu mu to.',
        ]);
});

it('opakované předání téhož konce tahu po vrácení dřívější zprávy je jen replay, ne konflikt klíče', function () {
    $a = Companies::create('Hájek podlahy');
    Outbound::at('2026-11-03 10:00');
    $customer = Outbound::customer($a, 'sms');
    $earlier = Outbound::queued($a, Outbound::send($a, $customer['room'], new ReminderTemplate, InitiatedBy::Assistant));
    $send = fn () => Outbound::send($a, $customer['room'], new HandoffTemplate, InitiatedBy::Reply, $customer['input'], 'turn:t-1:final');
    $first = $send();
    Outbound::undo($a, $earlier->id);

    $again = $send();

    expect($first->ok())->toBeTrue()
        ->and($again)->outcome->toBe(Outcome::Ok)->replayed->toBeTrue()
        ->and($again->data['message_id'])->toBe($first->data['message_id']);
});
