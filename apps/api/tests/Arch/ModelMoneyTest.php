<?php

use Tests\Support\Arch\PhpFiles;

/*
 * Model nedostává holé haléře (#2059): částku čte ve tvaru k vyslovení (`SpokenAmount`) a do nástroje ji posílá
 * jako číslo v téže jednotce (`MoneyInput`). Klíč `*_hellers` v aplikaci je proto znamení, že číslo v haléřích
 * jde modelu; API mobilu haléře nese pod jmény bez přípony.
 */

/** Kde klíč `*_hellers` ještě zbývá, a proč. Seznam se jen zkracuje. */
const HELLER_KEY_EXCEPTIONS = [
    'app/Domain/Dictation/Passes/DictationContext.php' => 'TODO(#2059): ceník diktátu v haléřích, jak model diktátu cenu vrací; mění se naráz s výstupem diktátu',
];

test('klíč s haléři (*_hellers) do pohledů pro model nejde', function () {
    $found = [];
    foreach (PhpFiles::under('app') as $path => $code) {
        if (preg_match_all('/[\'"]([a-z_]+_hellers)[\'"]/', PhpFiles::withoutComments($code), $keys) > 0) {
            $found[$path] = array_values(array_unique($keys[1]));
        }
    }

    expect(array_keys($found))->toEqualCanonicalizing(array_keys(HELLER_KEY_EXCEPTIONS));
});
