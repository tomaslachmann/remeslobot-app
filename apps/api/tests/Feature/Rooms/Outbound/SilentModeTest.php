<?php

use App\Domain\Assistant\Replies\HandoffTemplate;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\OutboundStatus;
use Tests\Support\Companies;
use Tests\Support\Outbound;
use Tests\Support\Outbound\ReminderTemplate;

/*
 * Režim „mluvím jen já“ (invariant §1.3): zákazník dostane šablonu předání, nic jiného za
 * řemeslníka parťák neřekne. Že tah místo odpovědi pošle předání a odpověď řemeslníkovi jako
 * návrh, zařídí #104; odchozí zprávy hlídají hranici, kterou tah nesmí obejít.
 */

beforeEach(fn () => Outbound::registerTestModules());
afterEach(fn () => Outbound::resetClock());

it('zákazník v režimu „mluvím jen já“, parťák odpovídá ve výloze: dostane šablonu předání', function () {
    $a = Companies::create('Hájek podlahy');
    Outbound::at('2026-11-03 10:00');
    $customer = Outbound::customer($a);
    Outbound::silent($a, $customer['person']);

    $message = Outbound::queued($a, Outbound::send($a, $customer['room'], new HandoffTemplate, InitiatedBy::Reply, $customer['input']));

    expect(Outbound::message($a, $message->id))->status->toBe(OutboundStatus::Sent)->template->toBe('handoff');
});

it('v režimu „mluvím jen já“ jiná šablona než předání zákazníkovi neodejde', function (string $channel, InitiatedBy $initiatedBy) {
    $a = Companies::create('Hájek podlahy');
    Outbound::at('2026-11-03 10:00');
    $customer = Outbound::customer($a, $channel);
    Outbound::silent($a, $customer['person']);

    $result = Outbound::send($a, $customer['room'], new ReminderTemplate, $initiatedBy, $customer['input']);

    expect($result->data['code'] ?? null)->toBe('silent_mode')
        ->and(Outbound::outgoing($a, $customer['room']))->toBe([]);
})->with(['storefront', 'sms'])->with([InitiatedBy::Reply, InitiatedBy::Assistant]);

// Rozhodnutí zakladatele 3. 11. 2026: „Řekne to v hovoru, vzkaz předá“ (bez SMS a okna na vrácení, #45).
it('mluvím jen já + hovor: šablona předání nejde SMS, Bára ji řekne v hovoru (šev pro #45)', function (bool $silent) {
    $a = Companies::create('Hájek podlahy');
    Outbound::at('2026-11-03 20:00');
    $call = Outbound::customer($a, 'phone');
    if ($silent) {
        Outbound::silent($a, $call['person']);
    }

    $result = Outbound::send($a, $call['room'], new HandoffTemplate, InitiatedBy::Reply, $call['input']);
    Outbound::dispatch('2026-11-03 20:01');

    expect($result->data['code'] ?? null)->toBe('spoken_in_call')
        ->and(Outbound::outgoing($a, $call['room']))->toBe([])
        ->and(Outbound::sms())->toBe([]);
})->with(['mluvím jen já' => true, 'běžný režim' => false]);
