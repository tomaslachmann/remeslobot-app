<?php

use Tests\Support\Arch\RegistryModules;

/*
 * Režimy DPH, základy ceny a typy dokladu jsou moduly v registrech (CLAUDE.md, #46, #48): jádro dokladů
 * se podle nich nevětví, jejich jména ani třídy nezná. Režimy a základy registruje sám registr, protože
 * výpočet běží bez kontejneru; typy dokladu service provider.
 */
dataset('registry dokladů', [
    'doklady' => ['app/Domain/Documents', ['VatModes', 'PriceBases', 'Types']],
]);

test('jádro dokladů nezná jména modulů, ta jsou jen v jejich podsložkách', function (string $dir, array $registries) {
    $names = RegistryModules::names($dir, $registries);

    expect($names)->not->toBe([])
        ->and(RegistryModules::literalsInCore($dir, $registries, $names))->toBe([]);
})->with('registry dokladů');
