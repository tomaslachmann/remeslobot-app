<?php

use App\Domain\Assistant\Charset\Cyrillic;

/*
 * Kontrola znakové sady (#1209): jen skript Unicode, žádný slovník ani význam věty.
 */

it('česká věta s diakritikou projde', function (string $text) {
    expect(Cyrillic::in($text))->toBeNull();
})->with([
    'diakritika' => 'Příliš žluťoučký kůň úpěl ďábelské ódy.',
    'prázdný text' => '',
    'čísla a znaky' => 'Cena je 1 200 Kč, volejte +420 777 123 456 nebo pište na jan@example.cz.',
    'emoji a uvozovky' => '„Dělám malování?“ 👍',
]);

it('najde slovo s azbukou, i když je to jediné písmeno, které vypadá jako latinka', function (string $text, string $word) {
    expect(Cyrillic::in($text))->toBe($word);
})->with([
    'azbukové a ve slově' => ['Dělаš malování?', 'Dělаš'],
    'celé ruské slovo' => ['Nejdřív se обычně přijede.', 'обычně'],
    'ukrajinské písmeno' => ['Dobrý den, їхати můžu zítra.', 'їхати'],
]);

it('v JSON vstupu nástroje najde azbuku v hodnotě i v hloubce, klíče a čísla ne', function () {
    expect(Cyrillic::inJson('{"text":"Dělаš malování?","claims":[]}'))->toBe('Dělаš')
        ->and(Cyrillic::inJson('{"card":{"choices":[{"label":"Ano"},{"label":"Нет"}]}}'))->toBe('Нет')
        ->and(Cyrillic::inJson('{"text":"Dělám malování?","n":5,"ok":true}'))->toBeNull()
        ->and(Cyrillic::inJson('není JSON'))->toBeNull();
});

it('výtka pro model cituje nalezené slovo', function () {
    expect(Cyrillic::rebuke('Dělаš'))->toContain('„Dělаš“');
});
