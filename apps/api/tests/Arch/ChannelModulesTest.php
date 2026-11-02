<?php

use Tests\Support\Arch\RegistryModules;

/*
 * Kanály zpráv jsou moduly v registru (CLAUDE.md): jádro místností se podle kanálu nevětví,
 * takže jméno kanálu jako hodnota v kódu je jen v podsložce jeho modulu.
 */
test('jádro místností nezná jména kanálů, ty jsou jen v jejich modulech', function () {
    $names = RegistryModules::names('app/Domain/Rooms', ['Channels']);

    expect($names)->not->toBe([])
        ->and(RegistryModules::literalsInCore('app/Domain/Rooms', ['Channels'], $names))->toBe([]);
});
