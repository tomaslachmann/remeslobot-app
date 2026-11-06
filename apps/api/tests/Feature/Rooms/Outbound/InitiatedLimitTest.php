<?php

use App\Domain\Assistant\Replies\HandoffTemplate;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\RoomMessage;
use Tests\Support\Companies;
use Tests\Support\Outbound;
use Tests\Support\Outbound\PaidRecheck;
use Tests\Support\Outbound\ReminderTemplate;

/*
 * Strop zahajovaných zpráv (#36, K10): parťák témuž zákazníkovi sám zahájí nejvýš 3 zprávy za
 * kalendářní den v čase firmy. Počítají se jen odeslané a den podle odeslání (rozhodnutí
 * zakladatele 3. 11. 2026 k review #186); vrácené a stažené ne. Odpovědi a zprávy na pokyn
 * řemeslníka se nepočítají. Hlídá ho převzetí k odeslání pod zámkem místnosti.
 */

beforeEach(fn () => Outbound::registerTestModules());
afterEach(fn () => Outbound::resetClock());

/**
 * @return list<string>
 */
function outboundStatuses(array $messages): array
{
    return array_map(fn (RoomMessage $message) => $message->status?->value.($message->status_reason === null ? '' : ":{$message->status_reason}"), $messages);
}

// Otázku řemeslníkovi po stropu zakládá konzument události stažení: WithdrawalQuestionsTest.
it('čtvrtou zprávu, kterou parťák zahajuje témuž zákazníkovi za den, dispečer neodešle', function () {
    $a = Companies::create('Hájek podlahy');
    Outbound::at('2026-11-03 10:00');
    $customer = Outbound::customer($a, 'sms');
    $results = array_map(fn () => Outbound::send($a, $customer['room'], new ReminderTemplate, InitiatedBy::Assistant), range(1, 5));

    Outbound::dispatch('2026-11-03 10:01');

    expect(array_map(fn ($result) => $result->ok(), $results))->toBe([true, true, true, true, true])
        ->and(outboundStatuses(Outbound::outgoing($a, $customer['room'])))
        ->toBe(['sent', 'sent', 'sent', 'withdrawn:initiated_limit', 'withdrawn:initiated_limit'])
        ->and(Outbound::sms())->toHaveCount(3);
});

it('vrácená ani stažená zpráva se do stropu nepočítá', function () {
    $a = Companies::create('Hájek podlahy');
    Outbound::at('2026-11-03 10:00');
    $customer = Outbound::customer($a, 'sms');
    $messages = array_map(fn () => Outbound::queued($a, Outbound::send($a, $customer['room'], new ReminderTemplate, InitiatedBy::Assistant)), range(1, 4));
    Outbound::undo($a, $messages[0]->id);

    Outbound::dispatch('2026-11-03 10:01');

    expect(outboundStatuses(Outbound::outgoing($a, $customer['room'])))->toBe(['undone', 'sent', 'sent', 'sent'])
        ->and(Outbound::proposals($a))->toBe([]);
});

it('strop počítá každého zákazníka zvlášť', function () {
    $a = Companies::create('Hájek podlahy');
    Outbound::at('2026-11-03 10:00');
    $first = Outbound::customer($a, 'sms');
    $second = Outbound::customer($a, 'sms', '+420731000222');
    foreach (range(1, 3) as $ignored) {
        Outbound::send($a, $first['room'], new ReminderTemplate, InitiatedBy::Assistant);
    }
    $other = Outbound::queued($a, Outbound::send($a, $second['room'], new ReminderTemplate, InitiatedBy::Assistant));

    Outbound::dispatch('2026-11-03 10:01');

    expect(Outbound::message($a, $other->id)->status)->toBe(OutboundStatus::Sent)
        ->and(Outbound::sms())->toHaveCount(4);
});

it('zákazník píše ve výloze počtvrté za den a parťák odpovídá: odpověď odejde', function () {
    $a = Companies::create('Hájek podlahy');
    Outbound::at('2026-11-03 10:00');
    $customer = Outbound::customer($a);
    foreach (range(1, 3) as $ignored) {
        Outbound::send($a, $customer['room'], new ReminderTemplate, InitiatedBy::Assistant);
    }
    foreach (range(1, 4) as $ignored) {
        Outbound::send($a, $customer['room'], new HandoffTemplate, InitiatedBy::Reply, Outbound::write($a, $customer));
    }

    expect(outboundStatuses(Outbound::outgoing($a, $customer['room'])))->toBe(array_fill(0, 7, 'sent'))
        ->and(Outbound::proposals($a))->toBe([]);
});

it('řemeslník počtvrté za den řekne „napiš Novákovi“: zpráva na jeho pokyn se do stropu nepočítá', function () {
    $a = Companies::create('Hájek podlahy');
    Outbound::at('2026-11-03 10:00');
    $customer = Outbound::customer($a, 'sms');
    foreach (range(1, 3) as $ignored) {
        Outbound::send($a, $customer['room'], new ReminderTemplate, InitiatedBy::Assistant);
    }
    foreach (range(1, 4) as $ignored) {
        Outbound::send($a, $customer['room'], new ReminderTemplate, InitiatedBy::Tradesman);
    }

    Outbound::dispatch('2026-11-03 10:01');

    expect(Outbound::sms())->toHaveCount(7);
});

it('den podle odeslání: zpráva zařazená večer a odeslaná ráno patří do dne odeslání', function () {
    $a = Companies::create('Hájek podlahy');
    Outbound::at('2026-11-03 10:00');
    $customer = Outbound::customer($a, 'sms');
    foreach (range(1, 3) as $ignored) {
        Outbound::send($a, $customer['room'], new ReminderTemplate, InitiatedBy::Assistant);
    }
    Outbound::dispatch('2026-11-03 10:01');
    Outbound::at('2026-11-03 20:00');
    $evening = Outbound::queued($a, Outbound::send($a, $customer['room'], new ReminderTemplate, InitiatedBy::Assistant));

    Outbound::dispatch('2026-11-04 08:00');

    expect($evening->local_date)->toBe('2026-11-03')
        ->and(Outbound::message($a, $evening->id))->status->toBe(OutboundStatus::Sent)->local_date->toBe('2026-11-04')
        ->and(Outbound::sms())->toHaveCount(4);
});

it('stažená zpráva (přeověření) se do stropu nepočítá', function () {
    $a = Companies::create('Hájek podlahy');
    Outbound::at('2026-11-03 10:00');
    $customer = Outbound::customer($a, 'sms');
    $messages = array_map(fn () => Outbound::queued($a, Outbound::send($a, $customer['room'], new ReminderTemplate, InitiatedBy::Assistant)), range(1, 4));
    PaidRecheck::$paid = [$messages[0]->id];

    Outbound::dispatch('2026-11-03 10:01');

    expect(outboundStatuses(Outbound::outgoing($a, $customer['room'])))->toBe(['withdrawn:test_paid', 'sent', 'sent', 'sent']);
});
