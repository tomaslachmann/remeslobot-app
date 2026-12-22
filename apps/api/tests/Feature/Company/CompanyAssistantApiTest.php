<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Company\Actions\ChooseAssistantPair;
use App\Domain\Users\AccessTokens;
use Tests\Support\Users\SignIns;

it('po výběru dvojice posílá API jméno, rod a tvary té dvojice', function (string $pair, string $name, string $gender, array $forms) {
    $token = SignIns::newUser($this);
    $company = $this->withToken($token)->getJson('/api/me')->json('companies.0.id');
    $userId = (string) app(AccessTokens::class)->userId($token);
    app(Actions::class)->run(Actor::tradesman($company, $userId), new ChooseAssistantPair($pair));

    $expected = ['name' => $name, 'gender' => $gender, 'sample_url' => null, 'forms' => $forms];

    expect($this->withToken($token)->getJson("/api/companies/{$company}")->json('assistant'))->toEqual($expected)
        ->and($this->withToken($token)->getJson('/api/me')->json('companies.0.assistant'))->toEqual($expected);
})->with([
    'Eva' => ['eva', 'Eva', 'female', ['genitive' => 'Evy', 'dative' => 'Evě', 'accusative' => 'Evu', 'instrumental' => 'Evou', 'possessive_plural' => 'Eviny']],
    'Tomáš' => ['tomas', 'Tomáš', 'male', ['genitive' => 'Tomáše', 'dative' => 'Tomášovi', 'accusative' => 'Tomáše', 'instrumental' => 'Tomášem', 'possessive_plural' => 'Tomášovy']],
]);
