<?php

use App\Domain\Actions\Actor;
use App\Domain\People\Actions\MergePersons;
use Tests\Support\ApiContract;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\People;
use Tests\Support\Rooms;

/*
 * Šev 1 (#1110): po sloučení lidí vede čtení přes staré ID na výsledného člověka a ve výpisu je
 * jen on; sloučený záznam je přesměrování, ne další člověk.
 */

it('čtení člověka přes staré ID vrátí výsledného člověka a výpis ukáže jen jeho', function () {
    ['token' => $token, 'company' => $company, 'user' => $user] = CompanyDetailsApi::owner($this);
    $firm = Companies::find($company);
    $into = People::create($firm, 'Jana Horáková', '+420777000111');
    $from = People::create($firm, 'Jana H.', '+420777000222');
    $room = Rooms::sms($firm, '+420777000111')->roomId;
    expect(CompanyActions::run($firm, new MergePersons($from, $into), actor: Actor::tradesman($company, $user->id))->ok())->toBeTrue();

    $read = $this->withToken($token)->getJson("/api/companies/{$company}/drawer/records/people/{$from}")->assertOk();
    $list = $this->withToken($token)->getJson("/api/companies/{$company}/drawer/records?kind=people")->assertOk();

    expect($read->json())->toMatchArray([
        'address' => "people/{$into}",
        'name' => 'Jana Horáková',
        'identifiers' => [['type' => 'phone', 'value' => '+420 777 000 111'], ['type' => 'phone', 'value' => '+420 777 000 222']],
        'room_id' => $room,
    ])
        ->and(array_column($list->json('items'), 'address'))->toBe(["people/{$into}"])
        ->and($list->json('count'))->toBe(1);
    ApiContract::matches($read, 'GET', '/companies/{company}/drawer/records/people/{person}');
});
