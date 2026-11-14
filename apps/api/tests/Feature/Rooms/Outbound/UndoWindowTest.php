<?php

use App\Domain\Actions\Action;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Outcome;
use App\Domain\Assistant\Replies\HandoffTemplate;
use App\Domain\Company\Company;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\Actions\RequeueMessage;
use App\Domain\Rooms\Outbound\Actions\RequeueOverInitiatedLimit;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\Outbound\UndoDeadline;
use App\Domain\Rooms\RoomMessage;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Outbound;
use Tests\Support\Outbound\PaidRecheck;
use Tests\Support\Outbound\ReminderTemplate;
use Tests\Support\Outbound\TestTransport;
use Tests\Support\Proposals;

/*
 * Okno na vrácení (ADR 0038, 0041; #36 bod 1: 1 minuta): mají ho jen mail a SMS, i u odpovědi
 * a u nového pokusu po „Poslat znovu“ a „Poslat i tak“ po stropu (#752); výloha a hovor ne.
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

/*
 * Nový pokus (#752). Hodiny testu jsou daleko za skutečným datem: souhlas „Poslat znovu“ platí od
 * dřívějšího z odpovědi a hodin databáze (`RequeueMessage::confirmedAt()`) a zpráva zákazníka, kterou
 * databáze zapsala svým časem, tak zůstane před ním a přeověření pokus nezastaví.
 */

/**
 * „Poslat znovu“: zprávu, kterou parťák zahajuje kanálem `$channel` večer (tiché hodiny ji podrží,
 * ani do výlohy neodejde hned), stáhne ráno v 10:01 přeověření a řemeslník v `$at` schválí návrh
 * „Poslat znovu?“ k ní. Vrátí staženou zprávu a akci nového pokusu.
 *
 * @return array{RoomMessage, Action}
 */
function undoWindowResend(Company $a, string $channel, string $at): array
{
    Outbound::at('2030-11-04 20:00');
    $message = Outbound::initiated($a, $channel);
    PaidRecheck::$paid = [$message->id];
    Outbound::dispatch('2030-11-05 10:01');
    expect(Outbound::message($a, $message->id))->status->toBe(OutboundStatus::Withdrawn)->status_reason->toBe('test_paid');
    Outbound::at($at);
    $proposal = Proposals::approval($a, $message->room_id, ['type' => 'resend_message', 'input' => [
        'message_id' => $message->id, 'person_id' => Outbound::roomPerson($a, $message->room_id), 'reason' => 'test_paid',
    ]]);
    expect(Proposals::answer($a, Proposals::tradesman($a), $proposal, ['decision' => 'approve'])->ok())->toBeTrue();

    return [$message, new RequeueMessage($message->id, $proposal)];
}

/**
 * „Poslat i tak“ po stropu: čtvrtou zprávu, kterou parťák zahajuje témuž zákazníkovi za den, stáhne
 * v 10:01 strop a řemeslník v `$at` odpoví na otázku stropu „Poslat i tak“. Vrátí staženou zprávu
 * a akci nového pokusu.
 *
 * @return array{RoomMessage, Action}
 */
function undoWindowOverLimit(Company $a, string $channel, string $at): array
{
    Outbound::at('2030-11-05 10:00');
    $customer = Outbound::customer($a, $channel);
    $messages = array_map(fn () => Outbound::queued($a, Outbound::send($a, $customer['room'], new ReminderTemplate, InitiatedBy::Assistant)), range(1, 4));
    Outbound::dispatch('2030-11-05 10:01');
    $message = Outbound::message($a, $messages[3]->id);
    expect($message)->status->toBe(OutboundStatus::Withdrawn)->status_reason->toBe('initiated_limit');
    Outbound::at($at);
    $question = Proposals::id(Proposals::raise($a, 'question', ['kind' => 'initiated_limit', 'local_date' => '2030-11-05', 'limit' => 3, 'withdrawal' => [
        'message_id' => $message->id, 'attempt' => 1, 'text' => $message->body, 'channel' => $message->channel,
    ]], $customer['room']));
    expect(Proposals::answer($a, Proposals::tradesman($a), $question, ['option' => 'send_anyway'])->ok())->toBeTrue();

    return [$message, new RequeueOverInitiatedLimit($message->id, 1, $question)];
}

/** Řemeslník v `$at` schválí nový pokus cestou `$path`; vrátí zprávu po zařazení. */
function undoWindowRequeued(Company $a, string $path, string $channel, string $at = '2030-11-05 10:05'): RoomMessage
{
    [$message, $requeue] = $path($a, $channel, $at);
    expect(CompanyActions::run($a, $requeue)->ok())->toBeTrue();

    return Outbound::message($a, $message->id);
}

dataset('requeue paths', ['„Poslat znovu“' => 'undoWindowResend', '„Poslat i tak“ po stropu' => 'undoWindowOverLimit']);

it('nový pokus mailem a SMS má minutu na vrácení a dispečer ho dřív nevezme', function (string $path, string $channel) {
    $a = Companies::create('Hájek podlahy');
    $queued = undoWindowRequeued($a, $path, $channel);
    $end = Outbound::at('2030-11-05 10:06');

    Outbound::dispatch('2030-11-05 10:05:59');
    $early = Outbound::message($a, $queued->id);
    Outbound::dispatch('2030-11-05 10:06');

    expect($queued)->status->toBe(OutboundStatus::Queued)->attempt->toBe(2)
        ->and($queued->dispatch_after?->equalTo($end))->toBeTrue()
        ->and(app(UndoDeadline::class)->of($queued)?->equalTo($end))->toBeTrue()
        ->and($early->status)->toBe(OutboundStatus::Queued)
        ->and(Outbound::message($a, $queued->id)->status)->toBe(OutboundStatus::Sent);
})->with('requeue paths')->with(['sms', 'email']);

it('nový pokus jde v okně vrátit: historie ukáže undo_until, po Vrátit neodejde', function (string $path, string $channel) {
    $a = Companies::create('Hájek podlahy');
    $queued = undoWindowRequeued($a, $path, $channel);

    Outbound::at('2030-11-05 10:05:59');
    $undone = Outbound::undo($a, $queued->id);
    Outbound::dispatch('2030-11-05 10:07');

    expect(Outbound::zulu(app(UndoDeadline::class)->of($queued)))->toBe('2030-11-05 09:06')
        ->and($undone->ok())->toBeTrue()
        ->and(Outbound::message($a, $queued->id))->status->toBe(OutboundStatus::Undone)->attempt->toBe(2);
})->with('requeue paths')->with(['sms', 'email']);

it('výloha nemá okno ani u nového pokusu: odejde hned', function (string $path) {
    $a = Companies::create('Hájek podlahy');
    $queued = undoWindowRequeued($a, $path, 'storefront');

    Outbound::dispatch('2030-11-05 10:05');

    expect($queued->dispatch_after?->equalTo(Outbound::at('2030-11-05 10:05')))->toBeTrue()
        ->and(app(UndoDeadline::class)->of($queued))->toBeNull()
        ->and(Outbound::message($a, $queued->id)->status)->toBe(OutboundStatus::Sent);
})->with('requeue paths');

it('e-mail starší 24 h po „Poslat i tak“ po stropu: okno stáří nevynuluje, kontrola stáří ho stáhne s otázkou', function () {
    $a = Companies::create('Hájek podlahy');
    $queued = undoWindowRequeued($a, 'undoWindowOverLimit', 'email', '2030-11-06 10:05');

    Outbound::dispatch('2030-11-06 10:05:59');
    $early = Outbound::message($a, $queued->id)->status;
    Outbound::dispatch('2030-11-06 10:06');

    expect(Outbound::zulu(app(UndoDeadline::class)->of($queued)))->toBe('2030-11-06 09:06')
        ->and($early)->toBe(OutboundStatus::Queued)
        ->and(Outbound::message($a, $queued->id))->status->toBe(OutboundStatus::Withdrawn)->status_reason->toBe('expired')
        ->and(array_map(fn ($sent) => $sent->reference, TestTransport::$sent))->not->toContain("{$queued->id}:2");
});
