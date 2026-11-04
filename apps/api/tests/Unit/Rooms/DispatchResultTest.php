<?php

use App\Domain\Rooms\Channels\DispatchResult;
use App\Domain\Rooms\Outbound\OutboundStatus;

/*
 * Výsledek odeslání od transportu (#396): důvod neodeslání nese payload události
 * `room.message_status_changed`, takže tvar kódu hlídá už vznik výsledku, ne až jeho zápis.
 */

it('neodeslání s kódem důvodu ve tvaru kódu události: výsledek selhalo s tímto důvodem', function () {
    expect(DispatchResult::failed('no_address'))->status->toBe(OutboundStatus::Failed)->reason->toBe('no_address');
});

it('důvod mimo tvar kódu události je chyba adaptéru: výjimka už při vzniku výsledku', function (string $reason) {
    expect(fn () => DispatchResult::failed($reason))->toThrow(LogicException::class);
})->with([
    'číslice' => ['smtp_550'],
    'velká písmena' => ['NoAddress'],
    'mezera' => ['no address'],
    'prázdný' => [''],
    'delší než 32 znaků' => [str_repeat('a', 33)],
]);
