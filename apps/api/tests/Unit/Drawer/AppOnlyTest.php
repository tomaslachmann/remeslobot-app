<?php

use App\Domain\Drawer\Records\AppOnly;

/*
 * Hodnoty jen pro aplikaci v řádku a záznamu šuplíku (#949): aplikace je dostane rozbalené,
 * model bez nich, a to i ve vnořených polích.
 */

it('pro model zmizí hodnota jen pro aplikaci i ze seznamu a seznam zůstane seznamem', function () {
    $stripped = AppOnly::strip([1, new AppOnly(2), 3]);

    expect($stripped)->toBe([1, 3])
        ->and(array_is_list($stripped))->toBeTrue()
        ->and(json_encode(AppOnly::strip(['visits' => ['a', new AppOnly('b'), 'c']])))->toBe('{"visits":["a","c"]}');
});

it('pro model zmizí hodnota jen pro aplikaci i ve vnořeném poli; klíče pole zůstanou', function () {
    expect(AppOnly::strip(['customer' => ['address' => 'people/1', 'name' => new AppOnly('Adam Novák')], 'progress' => new AppOnly(null)]))
        ->toBe(['customer' => ['address' => 'people/1']]);
});

it('pro aplikaci se rozbalí i hodnota uvnitř zabaleného pole', function () {
    expect(AppOnly::unwrap(['progress' => new AppOnly(['day' => new AppOnly(1), 'days' => 3]), 'sentence' => null]))
        ->toBe(['progress' => ['day' => 1, 'days' => 3], 'sentence' => null]);
});

it('každá hodnota pole jen pro aplikaci: klíče a pořadí zůstanou, pro aplikaci se vrátí beze změny', function () {
    $values = ['name' => 'Adam Novák', 'short_name' => null, 'name_forms' => ['accusative' => 'Nováka']];

    expect(array_keys(AppOnly::each($values)))->toBe(['name', 'short_name', 'name_forms'])
        ->and(AppOnly::unwrap(AppOnly::each($values)))->toBe($values)
        ->and(AppOnly::strip(AppOnly::each($values)))->toBe([]);
});
