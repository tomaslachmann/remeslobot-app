<?php

use App\Domain\Events\EventConsumers;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Steps\StepKind;
use Tests\Support\CistaDatabaze;
use Tests\Support\Firmy;
use Tests\Support\Outbound;
use Tests\Support\Outbound\PaidRecheck;
use Tests\Support\Outbound\ReminderTemplate;
use Tests\Support\Outbound\TestTransport;
use Tests\Support\Rooms;

/*
 * Zprávy parťáka v deníku (ADR 0033; rozhodnutí zakladatele 3. 11. 2026, bod 6: „zůstane stopa
 * v deníku“). Kroky zapisuje konzument logu nad `room.message_status_changed`, ne dispečer
 * po commitu: pád workeru mezi změnou stavu a krokem stopu neztratí. Konzument vidí jen
 * commitnuté události, proto bez obalující transakce.
 */

uses(CistaDatabaze::class);

beforeEach(fn () => Outbound::registerTestModules());
afterEach(fn () => Outbound::resetClock());

function recordMessageSteps(): void
{
    app(EventConsumers::class)->run();
}

it('zpráva držená tichými hodinami, zákazník mezitím napsal: v deníku zůstane „zahodil“ s důvodem, i když dispečer po stažení spadl', function () {
    $a = Firmy::vytvor('Hájek podlahy');
    Outbound::at('2026-11-03 20:00');
    $customer = Outbound::customer($a, 'sms');
    $message = Outbound::queued($a, Outbound::send($a, $customer['room'], new ReminderTemplate, InitiatedBy::Assistant));
    Outbound::at('2026-11-03 21:00');
    Rooms::sms($a, '+420731000111', 'Už jsem to vyřešil.');

    // Dispečer zprávu stáhne a „spadne“: kroky sám nepíše, další průchod zprávu jen přeskočí.
    Outbound::dispatch('2026-11-04 08:00');
    Outbound::dispatch('2026-11-04 08:01');
    $before = Outbound::steps($a);
    recordMessageSteps();
    recordMessageSteps();
    $steps = Outbound::steps($a);

    expect($before)->toBe([])
        ->and(Outbound::message($a, $message->id)->status)->toBe(OutboundStatus::Withdrawn)
        ->and($steps)->toHaveCount(1)
        ->and($steps[0]->kind)->toBe(StepKind::Discarded)
        ->and($steps[0]->result)->toEqual([
            'message_id' => $message->id, 'room_id' => $customer['room'], 'initiated_by' => 'assistant',
            'status' => 'withdrawn', 'reason' => 'customer_wrote',
        ]);
});

it('přeověření z jiného modulu zprávu zastaví: v deníku je jeho důvod', function () {
    $a = Firmy::vytvor('Hájek podlahy');
    Outbound::at('2026-11-03 20:00');
    $message = Outbound::initiated($a);
    PaidRecheck::$paid = [$message->id];

    Outbound::dispatch('2026-11-04 08:00');
    recordMessageSteps();

    expect(Outbound::steps($a)[0]->result['reason'] ?? null)->toBe('test_paid');
});

it('dohledání ukáže, že zpráva odešla: v deníku je „udělal“ jednou', function () {
    $a = Firmy::vytvor('Hájek podlahy');
    Outbound::at('2026-11-03 10:00');
    $message = Outbound::initiated($a, 'email');
    TestTransport::$send = 'timeout';
    Outbound::dispatch('2026-11-03 10:01');
    TestTransport::$lookup = 'sent';

    Outbound::dispatch('2026-11-03 10:02');
    recordMessageSteps();
    recordMessageSteps();
    $steps = Outbound::steps($a);

    expect($steps)->toHaveCount(1)
        ->and($steps[0]->kind)->toBe(StepKind::Did)
        ->and($steps[0]->result)->toEqual(['message_id' => $message->id, 'room_id' => $message->room_id, 'initiated_by' => 'assistant', 'status' => 'sent']);
});
