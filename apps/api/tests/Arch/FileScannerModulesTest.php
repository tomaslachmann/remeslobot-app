<?php

use Tests\Support\Arch\RegistryModules;

/*
 * Adaptéry kontroly virů jsou moduly v registru (CLAUDE.md, #160): modul souborů se podle
 * adaptéru nevětví a jeho jméno zná jen modul sám.
 */
test('modul souborů nezná jména adaptérů kontroly virů', function () {
    $names = RegistryModules::names('app/Domain/Files/Scanning', ['Scanners']);

    expect($names)->toEqualCanonicalizing(['clamav', 'fake'])
        ->and(RegistryModules::literalsInCore('app/Domain/Files', ['Scanning/Scanners'], $names))->toBe([]);
});
