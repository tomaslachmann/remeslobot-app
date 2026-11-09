<?php

use App\Domain\People\Actions\RecordUnverifiedContact;
use Tests\Support\ApiContract;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\Companies;
use Tests\Support\People;
use Tests\Support\Proposals;
use Tests\Support\Rooms;

/*
 * Řemeslník vidí neověřený kontakt zákazníka (#804, řádek 1 tabulky): u člověka v hlavičce místnosti
 * a v kartě návrhu v té místnosti jako druh a hodnota. Bez kontaktu klíč v odpovědi není.
 */

const UNVERIFIED_SHOWN = [['type' => 'phone', 'value' => '+420 777 123 456']];

beforeEach(function () {
    ['token' => $this->token, 'company' => $companyId] = CompanyDetailsApi::owner($this);
    $this->company = Companies::find($companyId);
    $this->person = People::create($this->company, 'Jana Horáková', '+420731000111');
    $this->room = Rooms::sms($this->company, '+420731000111', 'Dobrý den.')->roomId;
    $this->roomUrl = "/api/companies/{$this->company->id}/rooms/{$this->room}";
});

it('hlavička místnosti ukáže kontakt označený jako neověřený', function () {
    People::run($this->company, new RecordUnverifiedContact($this->person, 'Jana Horáková', ['phone' => '777123456']));

    $room = $this->withToken($this->token)->getJson($this->roomUrl)->assertOk();
    ApiContract::matches($room, 'GET', '/companies/{company}/rooms/{room}');

    expect($room->json('person.unverified_contacts'))->toBe(UNVERIFIED_SHOWN);
});

it('karta návrhu v místnosti ukáže tentýž kontakt', function () {
    People::run($this->company, new RecordUnverifiedContact($this->person, 'Jana Horáková', ['phone' => '777123456']));
    Proposals::raise($this->company, 'notice', ['text' => 'Hotovo.'], (string) $this->room, subjectType: 'room');

    $list = $this->withToken($this->token)->getJson("/api/companies/{$this->company->id}/proposals")->assertOk();
    ApiContract::matches($list, 'GET', '/companies/{company}/proposals');

    expect($list->json('proposals.0.customer.unverified_contacts'))->toBe(UNVERIFIED_SHOWN);
});

it('bez uvedeného kontaktu klíč v odpovědi není', function () {
    $room = $this->withToken($this->token)->getJson($this->roomUrl)->assertOk();

    expect($room->json('person'))->not->toHaveKey('unverified_contacts');
});
