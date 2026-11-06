<?php

use App\Domain\BusinessRegister\Ico;
use App\Domain\BusinessRegister\InvalidIco;

it('platné IČO převede na osm číslic bez mezer', function (string $written, string $ico) {
    expect(Ico::parse($written)->value)->toBe($ico);
})->with([
    ['27082440', '27082440'],
    ['088 12 349', '08812349'],
    'starší zápis bez úvodních nul' => ['123455', '00123455'],
    'zbytek 0 dává kontrolní 1' => ['11111119', '11111119'],
    'zbytek 1 dává kontrolní 0' => ['45678901', '45678901'],
    'nezlomitelné mezery' => ["088\u{00A0}12\u{00A0}349", '08812349'],
]);

it('IČO se špatnou kontrolní číslicí nebo tvarem odmítne bez opakování hodnoty', function (string $written) {
    try {
        Ico::parse($written);
        $this->fail('IČO mělo být odmítnuto.');
    } catch (InvalidIco $e) {
        expect($e->reasonCode)->toBe('invalid_ico')
            ->and($e->getMessage())->toBe(InvalidIco::create()->getMessage())
            ->and($e->data)->toBe([]);
    }
})->with(['27082441', '', '   ', '123456789', '2708244a', 'CZ27082440', '-2708244', '2708.244']);
