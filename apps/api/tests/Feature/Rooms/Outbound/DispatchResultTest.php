<?php

use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\Actions\RecordDispatch;
use App\Domain\Rooms\Outbound\OutboundStatus;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Outbound;
use Tests\Support\Outbound\ReminderTemplate;

/*
 * Výsledek odeslání patří jen pokusu, který dispečer převzal (#756, pojistka P2 z review #752):
 * zprávu, která čeká ve frontě se stejným pokusem, nezmění. Přechod `queued → unknown` patří jen „Vrátit“.
 */

beforeEach(fn () => Outbound::registerTestModules());
afterEach(fn () => Outbound::resetClock());

it('výsledek pokusu, který dispečer ještě nepřevzal, zprávu ve frontě nezmění', function (OutboundStatus $status) {
    $a = Companies::create('Hájek podlahy');
    Outbound::at('2026-11-03 10:00');
    $queued = Outbound::queued($a, Outbound::send($a, Outbound::customer($a, 'email')['room'], new ReminderTemplate, InitiatedBy::Assistant));

    $result = CompanyActions::run($a, new RecordDispatch($queued->id, 1, $status, 'test', 'ref-1'));

    expect($result->data)->toMatchArray(['applied' => false, 'status' => OutboundStatus::Queued->value])
        ->and(Outbound::message($a, $queued->id))->status->toBe(OutboundStatus::Queued)->provider_message_id->toBeNull();
})->with([OutboundStatus::Unknown, OutboundStatus::Sent, OutboundStatus::Failed]);

it('výsledek převzatého pokusu se zapíše', function () {
    $a = Companies::create('Hájek podlahy');
    Outbound::at('2026-11-03 10:00');
    $queued = Outbound::queued($a, Outbound::send($a, Outbound::customer($a, 'email')['room'], new ReminderTemplate, InitiatedBy::Assistant));
    Outbound::dispatch('2026-11-03 10:02');

    expect(Outbound::message($a, $queued->id))->status->toBe(OutboundStatus::Sent)->provider->toBe('test');
});
