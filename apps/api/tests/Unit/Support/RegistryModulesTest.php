<?php

use Tests\Support\Arch\RegistryModules;

/*
 * Registr ve vnořené složce (`Vat/Modes`): jmenný prostor modulu má jiný oddělovač než cesta,
 * kontrola tříd modulů v jádře ho musí přesto najít.
 */

it('najde v jádře třídu modulu z vnořeného registru', function () {
    expect(RegistryModules::moduleClassesInCore('tests/Fixtures/Arch/NestedRegistry', ['Vat/Modes'], []))
        ->toBe(['Core.php: Vat/Modes/Sample/SampleModule']);
});

it('povolený soubor u vnořeného registru projde', function () {
    expect(RegistryModules::moduleClassesInCore('tests/Fixtures/Arch/NestedRegistry', ['Vat/Modes'], ['Core.php']))
        ->toBe([]);
});
