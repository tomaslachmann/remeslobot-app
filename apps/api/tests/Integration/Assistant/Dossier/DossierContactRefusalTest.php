<?php

use App\Domain\Events\CueSubject;
use App\Domain\People\Actions\SetContactRefusal;
use Tests\Support\Appointments;
use Tests\Support\Assistant\Dossiers;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;

/*
 * Zákaz kontaktu ve složce Hlídače (#1038 část 3): u člověka místnosti je `contact_refused`, aby Hlídač zákazníkovi,
 * který řekl „nepište mi“, zprávu nenavrhoval (pokyn režimu). Zprávu by i tak zastavila hranice odchozích zpráv.
 */

uses(CleanDatabase::class);

it('složka místnosti řekne, jestli zákazník nechce zprávy, a „zase pište“ to vrátí', function () {
    $a = Appointments::scene();
    $room = Dossiers::room($a->company, $a->customerId);
    $person = fn (): array => Dossiers::of($a->company, CueSubject::ROOM, $room)['who']['person'];

    $before = $person();
    expect(CompanyActions::run($a->company, new SetContactRefusal($a->customerId, true))->ok())->toBeTrue();
    $refused = $person();
    expect(CompanyActions::run($a->company, new SetContactRefusal($a->customerId, false))->ok())->toBeTrue();

    expect($before['contact_refused'])->toBeFalse()
        ->and($refused['contact_refused'])->toBeTrue()
        ->and($person()['contact_refused'])->toBeFalse();
});
