<?php

use App\Domain\Ai\LatinOnly;
use App\Domain\Ai\Reply;

/*
 * Kontrola znakové sady (#1209, zakladatel 19. 11. 2026): každé písmeno je z latinky, jiné písmo neprojde.
 * Jen skript Unicode, žádný slovník ani význam věty.
 */

it('latinka s českou diakritikou, číslice, interpunkce, symboly a emoji projdou', function (string $text) {
    expect(LatinOnly::in($text))->toBeNull();
})->with([
    'diakritika' => 'Příliš žluťoučký kůň úpěl ďábelské ódy.',
    'prázdný text' => '',
    'čísla a znaky' => 'Cena je 1 200 Kč, volejte +420 777 123 456 nebo pište na jan@example.cz.',
    'uvozovky, pomlčka, euro, stupně, procenta' => '„Dělám malování?“ – za 50 € při 20 °C a 15 %.',
    'emoji' => 'Děkuji 👍🙂',
    'ß' => 'Straße a Maß',
    'kombinační znak' => "Cafe\u{0301} a a\u{030C}",
    'ZWJ emoji' => "Rodina \u{1F468}\u{200D}\u{1F469}\u{200D}\u{1F467}",
    'mikro' => 'Průměr 5 µm',
]);

it('najde slovo s písmenem mimo latinku', function (string $text, string $word) {
    expect(LatinOnly::in($text))->toBe($word);
})->with([
    'azbukové a ve slově' => ['Dělаš malování?', 'Dělаš'],
    'celé ruské slovo' => ['Nejdřív se обычně přijede.', 'обычně'],
    'ukrajinské písmeno' => ['Dobrý den, їхати můžu zítra.', 'їхати'],
    'čínský znak' => ['Dobrý den, 你好 zítra.', '你好'],
    'řečtina' => ['Cena je α zítra.', 'α'],
    'ohm' => ['Odpor 10 kΩ platí.', 'kΩ'],
    'znak na začátku a konci' => ["Ω\nDobrý den", 'Ω'],
]);

it('text, který není platné UTF-8, neprojde', function () {
    expect(LatinOnly::in("Dobrý den \xFF"))->toBe(LatinOnly::UNREADABLE);
});

it('dlouhý text bez mezer s cizím znakem na konci se najde rychle a celý', function () {
    $word = str_repeat('a', 200000).'Ω';

    expect(LatinOnly::in($word))->toBe($word);
});

it('výtka radí psát jednotky latinkou', function () {
    expect(LatinOnly::rebuke('kΩ'))->toContain('„ohm“');
});

it('Reply::outputText nepustí text s jiným písmem, ať volající použije zálohu', function () {
    $reply = fn (string $sentence) => Reply::withText(json_encode(['sentence' => $sentence], JSON_UNESCAPED_UNICODE));

    expect($reply('Posunul jsem termín.')->outputText('sentence', 100))->toBe('Posunul jsem termín.')
        ->and($reply('Posunul jsem обычně termín.')->outputText('sentence', 100))->toBeNull();
});

it('v JSON vstupu nástroje najde jiné písmo v hodnotě i v hloubce, klíče a čísla ne', function () {
    expect(LatinOnly::inJson('{"text":"Dělаš malování?","claims":[]}'))->toBe('Dělаš')
        ->and(LatinOnly::inJson('{"card":{"choices":[{"label":"Ano"},{"label":"你好"}]}}'))->toBe('你好')
        ->and(LatinOnly::inJson('{"text":"Dělám malování za 5 €?","n":5,"ok":true}'))->toBeNull()
        ->and(LatinOnly::inJson('není JSON'))->toBeNull();
});

it('výtka pro model cituje nalezené slovo', function () {
    expect(LatinOnly::rebuke('Dělаš'))->toContain('„Dělаš“');
});
