<?php

use Tests\Support\Arch\RegistryModules;

/*
 * Režimy DPH a základy ceny jsou moduly v registrech (CLAUDE.md, #46): jádro dokladů se podle nich
 * nevětví, jejich jména ani třídy nezná. Výpočet běží bez kontejneru, proto je registruje sám
 * registr, ne service provider.
 */
dataset('registry dokladů', [
    'doklady' => ['app/Domain/Documents', ['VatModes', 'PriceBases'], ['VatModes/VatModes.php', 'PriceBases/PriceBases.php']],
]);

test('jádro dokladů nezná jména modulů, ta jsou jen v jejich podsložkách', function (string $dir, array $registries) {
    $names = RegistryModules::names($dir, $registries);

    expect($names)->not->toBe([])
        ->and(RegistryModules::literalsInCore($dir, $registries, $names))->toBe([]);
})->with('registry dokladů');

test('na třídy modulů odkazuje v jádře dokladů jen jejich registr', function (string $dir, array $registries, array $allowed) {
    expect(RegistryModules::moduleClassesInCore($dir, $registries, $allowed))->toBe([]);
})->with('registry dokladů');
