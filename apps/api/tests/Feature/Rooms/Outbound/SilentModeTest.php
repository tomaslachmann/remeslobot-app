<?php

use App\Domain\Assistant\Replies\HandoffTemplate;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\OutboundStatus;
use Tests\Support\Firmy;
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
    $a = Firmy::vytvor('Hájek podlahy');
    Outbound::at('2026-11-03 10:00');
    $customer = Outbound::customer($a);
    Outbound::silent($a, $customer['person']);

    $message = Outbound::queued($a, Outbound::send($a, $customer['room'], new HandoffTemplate, InitiatedBy::Reply, $customer['input']));

    expect(Outbound::message($a, $message->id))->status->toBe(OutboundStatus::Sent)->template->toBe('handoff');
});

it('v režimu „mluvím jen já“ jiná šablona než předání zákazníkovi neodejde', function (string $channel, InitiatedBy $initiatedBy) {
    $a = Firmy::vytvor('Hájek podlahy');
    Outbound::at('2026-11-03 10:00');
    $customer = Outbound::customer($a, $channel);
    Outbound::silent($a, $customer['person']);

    $result = Outbound::send($a, $customer['room'], new ReminderTemplate, $initiatedBy, $customer['input']);

    expect($result->data['code'] ?? null)->toBe('silent_mode')
        ->and(Outbound::outgoing($a, $customer['room']))->toBe([]);
})->with(['storefront', 'phone'])->with([InitiatedBy::Reply, InitiatedBy::Assistant]);

it('mluvím jen já + hovor: volající dostane šablonu předání (vzkaz a take_message řídí tah, #45)', function () {
    $a = Firmy::vytvor('Hájek podlahy');
    Outbound::at('2026-11-03 20:00');
    $call = Outbound::customer($a, 'phone');
    Outbound::silent($a, $call['person']);

    $message = Outbound::queued($a, Outbound::send($a, $call['room'], new HandoffTemplate, InitiatedBy::Reply, $call['input']));
    Outbound::dispatch('2026-11-03 20:01');

    expect(Outbound::message($a, $message->id))->status->toBe(OutboundStatus::Sent)->channel->toBe('sms')
        ->and(Outbound::sms()[0]['text'] ?? null)->toEndWith('Tohle vám řekne řemeslník sám, napíšu mu to.');
});
