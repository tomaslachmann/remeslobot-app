<?php

use App\Domain\Actions\Outcome;
use App\Domain\Assistant\Replies\HandoffTemplate;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Steps\StepKind;
use Tests\Support\Firmy;
use Tests\Support\Outbound;
use Tests\Support\Outbound\ReminderTemplate;

/*
 * Strop zahajovaných zpráv (#36, K10): parťák témuž zákazníkovi sám zahájí nejvýš 3 zprávy za
 * kalendářní den v čase firmy. Odpovědi a zprávy na pokyn řemeslníka se nepočítají.
 */

beforeEach(fn () => Outbound::registerTestModules());
afterEach(fn () => Outbound::resetClock());

it('čtvrtou zprávu, kterou parťák zahajuje témuž zákazníkovi za den, odmítne pevná hranice a vznikne otázka řemeslníkovi', function () {
    $a = Firmy::vytvor('Hájek podlahy');
    Outbound::at('2026-11-03 10:00');
    $customer = Outbound::customer($a, 'sms');
    $results = array_map(fn () => Outbound::send($a, $customer['room'], new ReminderTemplate, InitiatedBy::Assistant), range(1, 5));
    $proposals = Outbound::proposals($a);
    $steps = Outbound::steps($a);

    expect(array_map(fn ($result) => $result->outcome, $results))
        ->toBe([Outcome::Ok, Outcome::Ok, Outcome::Ok, Outcome::RejectedHardLimit, Outcome::RejectedHardLimit])
        ->and(Outbound::outgoing($a, $customer['room']))->toHaveCount(3)
        ->and($proposals)->toHaveCount(1)
        ->and($proposals[0])->type->toBe('question')->subject_type->toBe('room')->subject_id->toBe($customer['room'])
        ->and($proposals[0]->payload)->toEqual(['kind' => 'initiated_limit', 'local_date' => '2026-11-03', 'limit' => 3])
        ->and(array_map(fn ($step) => $step->kind, $steps))->toBe([StepKind::Discarded, StepKind::Discarded])
        ->and($steps[0]->result)->toMatchArray(['initiated_by' => 'assistant', 'outcome' => 'rejected_hard_limit'])
        ->and($steps[0]->action_invocation_id)->toBe($results[3]->invocationId);
});

it('strop počítá každého zákazníka zvlášť', function () {
    $a = Firmy::vytvor('Hájek podlahy');
    Outbound::at('2026-11-03 10:00');
    $first = Outbound::customer($a, 'sms');
    $second = Outbound::customer($a, 'sms', '+420731000222');
    foreach (range(1, 3) as $ignored) {
        Outbound::send($a, $first['room'], new ReminderTemplate, InitiatedBy::Assistant);
    }

    expect(Outbound::send($a, $second['room'], new ReminderTemplate, InitiatedBy::Assistant)->ok())->toBeTrue();
});

it('zákazník píše ve výloze počtvrté za den a parťák odpovídá: odpověď odejde', function () {
    $a = Firmy::vytvor('Hájek podlahy');
    Outbound::at('2026-11-03 10:00');
    $customer = Outbound::customer($a);
    foreach (range(1, 3) as $ignored) {
        Outbound::send($a, $customer['room'], new ReminderTemplate, InitiatedBy::Assistant);
    }
    $results = [];
    foreach (range(1, 4) as $ignored) {
        $input = Outbound::write($a, $customer);
        $results[] = Outbound::send($a, $customer['room'], new HandoffTemplate, InitiatedBy::Reply, $input);
    }

    expect(array_map(fn ($result) => $result->ok(), $results))->toBe([true, true, true, true])
        ->and(Outbound::proposals($a))->toBe([]);
});

it('řemeslník počtvrté za den řekne „napiš Novákovi“: zpráva na jeho pokyn se do stropu nepočítá', function () {
    $a = Firmy::vytvor('Hájek podlahy');
    Outbound::at('2026-11-03 10:00');
    $customer = Outbound::customer($a, 'sms');
    foreach (range(1, 3) as $ignored) {
        Outbound::send($a, $customer['room'], new ReminderTemplate, InitiatedBy::Assistant);
    }

    $results = array_map(fn () => Outbound::send($a, $customer['room'], new ReminderTemplate, InitiatedBy::Tradesman), range(1, 4));

    expect(array_map(fn ($result) => $result->ok(), $results))->toBe([true, true, true, true]);
});

it('parťák zahajuje 3 zprávy ve 23:00 a další v 0:30: ta v 0:30 je první zpráva nového dne v čase firmy', function () {
    $a = Firmy::vytvor('Hájek podlahy');
    Outbound::at('2026-11-03 23:00');
    $customer = Outbound::customer($a, 'sms');
    foreach (range(1, 3) as $ignored) {
        Outbound::send($a, $customer['room'], new ReminderTemplate, InitiatedBy::Assistant);
    }

    Outbound::at('2026-11-04 00:30');
    $message = Outbound::queued($a, Outbound::send($a, $customer['room'], new ReminderTemplate, InitiatedBy::Assistant));

    expect($message->local_date)->toBe('2026-11-04')
        ->and(Outbound::zulu($message->held_until))->toBe('2026-11-04 07:00');
});
