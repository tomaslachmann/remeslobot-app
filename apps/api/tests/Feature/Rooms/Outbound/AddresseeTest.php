<?php

use App\Domain\Assistant\Replies\HandoffTemplate;
use App\Domain\Rooms\IncomingMessage;
use App\Domain\Rooms\InitiatedBy;
use Illuminate\Support\Str;
use Tests\Support\Companies;
use Tests\Support\Outbound;
use Tests\Support\Rooms;

/*
 * Komu odpověď odejde (#36, review #186 L8): autorovi zprávy, na kterou odpovídá, i když je to
 * kontaktní osoba, ne člověk místnosti.
 */

beforeEach(fn () => Outbound::registerTestModules());
afterEach(fn () => Outbound::resetClock());

it('odpověď na SMS kontaktní osoby jde na její číslo, ne na číslo zákazníka místnosti', function () {
    $a = Companies::create('Hájek podlahy');
    Outbound::at('2026-11-03 10:00');
    $customer = Outbound::customer($a, 'sms');
    $contact = Rooms::receive($a, new IncomingMessage('sms', 'telnyx', (string) Str::uuid7(), 'Tady manželka, kdy přijedete?', senderAddress: '+420731000222', roomPersonId: $customer['person']));

    Outbound::queued($a, Outbound::send($a, $customer['room'], new HandoffTemplate, InitiatedBy::Reply, (string) $contact->messageId));
    Outbound::dispatch('2026-11-03 10:01');

    expect($contact->roomId)->toBe($customer['room'])
        ->and(array_column(Outbound::sms(), 'phone'))->toBe(['+420731000222']);
});
