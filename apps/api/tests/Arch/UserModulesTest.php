<?php

use Tests\Support\Arch\RegistryModules;

/*
 * Způsoby přihlášení (telefon s SMS, Apple, Google), povinné souhlasy, právní dokumenty
 * (#176) a ovladače SMS jsou moduly v registrech (CLAUDE.md, #13): jádro se podle nich
 * nevětví, jejich jména ani třídy nezná. Registruje je jen service provider modulu; režimy DPH
 * a základy ceny (#46) jejich registr, protože výpočet dokladů běží bez kontejneru.
 */
dataset('registry modulů', [
    'uživatelé' => ['app/Domain/Users', ['Methods', 'Consents', 'LegalDocuments'], ['UsersServiceProvider.php']],
    'SMS' => ['app/Domain/Sms', ['Drivers'], ['SmsServiceProvider.php']],
    'doklady' => ['app/Domain/Documents', ['VatModes', 'PriceBases'], ['VatModes/VatModes.php', 'PriceBases/PriceBases.php']],
]);

test('jádro nezná jména modulů, ta jsou jen v jejich podsložkách', function (string $dir, array $registries) {
    $names = RegistryModules::names($dir, $registries);

    expect($names)->not->toBe([])
        ->and(RegistryModules::literalsInCore($dir, $registries, $names))->toBe([]);
})->with('registry modulů');

test('na třídy modulů odkazuje v jádře jen service provider', function (string $dir, array $registries, array $allowed) {
    expect(RegistryModules::moduleClassesInCore($dir, $registries, $allowed))->toBe([]);
})->with('registry modulů');
