<?php

use Tests\Support\Arch\RegistryModules;

/*
 * Registr ve vnořené složce (`Vat/Modes`): jmenný prostor modulu má jiný oddělovač než cesta,
 * kontrola tříd modulů v jádře ho musí přesto najít.
 */

it('v jednom souboru najde více tříd z vnořeného registru', function () {
    expect(RegistryModules::moduleClassesInCore('tests/Fixtures/Arch/NestedRegistry', ['Vat/Modes'], []))
        ->toEqualCanonicalizing([
            'Core.php: Vat/Modes/Sample/SampleModule',
            'Core.php: Vat/Modes/Sample/SecondModule',
        ]);
});

it('povolený soubor u vnořeného registru projde', function () {
    expect(RegistryModules::moduleClassesInCore('tests/Fixtures/Arch/NestedRegistry', ['Vat/Modes'], ['Core.php']))
        ->toBe([]);
});
