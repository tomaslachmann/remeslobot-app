<?php

use App\Domain\BusinessRegister\EconomicActivitiesCast;
use App\Domain\BusinessRegister\EconomicActivity;
use App\Domain\Company\Company;

it('ukládá i načítá činnosti jako hodnoty a zachová null, prázdný seznam a neznámý název', function (?array $activities) {
    $cast = new EconomicActivitiesCast;
    $company = new Company;

    $stored = $cast->set($company, 'economic_activities', $activities, []);
    expect($cast->get($company, 'economic_activities', $stored, []))->toEqual($activities);
})->with([
    'neznámé' => [null],
    'žádné' => [[]],
    'známé a neznámé názvy' => [[new EconomicActivity('43330', 'Podlahy'), new EconomicActivity('99999', null)]],
]);
