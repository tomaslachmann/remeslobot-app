<?php

use Tests\Support\Arch\RegistryModules;

/*
 * Způsoby přihlášení (telefon s SMS, Apple, Google), povinné souhlasy, právní dokumenty
 * (#176), kanály ověřovacího kódu (#210) a ovladače SMS jsou moduly v registrech (CLAUDE.md, #13): jádro se podle nich
 * nevětví, jejich jména ani třídy nezná. Registruje je jen service provider modulu.
 */
dataset('registry modulů', [
    'uživatelé' => ['app/Domain/Users', ['Methods', 'Consents', 'LegalDocuments', 'Codes/Channels']],
    'SMS' => ['app/Domain/Sms', ['Drivers']],
]);

test('jádro nezná jména modulů, ta jsou jen v jejich podsložkách', function (string $dir, array $registries) {
    $names = RegistryModules::names($dir, $registries);

    expect($names)->not->toBe([])
        ->and(RegistryModules::literalsInCore($dir, $registries, $names))->toBe([]);
})->with('registry modulů');
