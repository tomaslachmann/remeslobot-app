<?php

use App\Domain\Sms\Usage\ProviderUsage;
use App\Domain\Sms\Usage\SmsParts;

/*
 * Počítání částí SMS (#1035): GSM-7 (160/153) a UCS-2 (70/67), znak se mezi části nedělí.
 */

it('odpověď o 250 znacích s diakritikou má 4 části', function () {
    $text = str_repeat('Dobrý den, přijedu zítra v osm. ', 8); // 8 × 32 = 256 → ořez na 250
    $text = mb_substr($text, 0, 250);

    expect(mb_strlen($text))->toBe(250)->and(SmsParts::count($text))->toBe(4);
});

it('hrany UCS-2: 70 znaků je jedna SMS, 71 jsou dvě, 134 dvě, 135 tři', function (int $length, int $parts) {
    expect(SmsParts::count(str_repeat('ě', $length)))->toBe($parts);
})->with([[1, 1], [70, 1], [71, 2], [134, 2], [135, 3], [201, 3], [202, 4]]);

it('hrany GSM-7: 160 znaků je jedna SMS, 161 jsou dvě, 306 dvě, 307 tři', function (int $length, int $parts) {
    expect(SmsParts::count(str_repeat('a', $length)))->toBe($parts);
})->with([[1, 1], [160, 1], [161, 2], [306, 2], [307, 3]]);

it('prázdný text je jedna část', function () {
    expect(SmsParts::count(''))->toBe(1);
});

it('rozšířený znak GSM zabere dva septety a nedělí se mezi části', function () {
    // 80 × „€“ = 160 septetů: jedna SMS; 81 × „€“ = 162: dvě části po 76 znacích (152 septetů), ne 153.
    expect(SmsParts::count(str_repeat('€', 80)))->toBe(1)
        ->and(SmsParts::count(str_repeat('€', 81)))->toBe(2)
        ->and(SmsParts::count(str_repeat('a', 159).'€'))->toBe(2);
});

it('jeden znak mimo GSM přepne celou zprávu do UCS-2', function () {
    expect(SmsParts::count(str_repeat('a', 69).'č'))->toBe(1)
        ->and(SmsParts::count(str_repeat('a', 70).'č'))->toBe(2);
});

it('znak mimo základní rovinu (emoji) má v UCS-2 dvě jednotky a nerozdělí se', function () {
    // 69 + 2 = 71 > 70: dvě části po 67; 68 + 2 = 70 se vejde do jedné; 66 + 3 × 2 = 72: emoji se nevejde za 66 (68 > 67), jde celé na druhou část.
    expect(SmsParts::count(str_repeat('ě', 69).'😀'))->toBe(2)
        ->and(SmsParts::count(str_repeat('ě', 68).'😀'))->toBe(1)
        ->and(SmsParts::count(str_repeat('ě', 66).'😀😀😀'))->toBe(2);
});

it('cena z textu na miliontiny měny', function (string $price, ?int $micro) {
    expect(ProviderUsage::priceMicro($price))->toBe($micro);
})->with([['0.0589', 58900], ['0.0057', 5700], ['1', 1_000_000], ['12.5', 12_500_000], ['0.1234567', 123456], ['', null], ['-1', null], ['abc', null], ['1.2x', null], ['.5', null]]);

it('rozšířený znak GSM se nedělí přes hranici části', function () {
    // 152 + 2 > 153: euro jde celé na druhou část; naivní dělení po 153 septetech by dalo 2 části.
    expect(SmsParts::count(str_repeat('a', 152).'€'.str_repeat('a', 152)))->toBe(3);
});

it('znak mimo základní rovinu se nedělí přes hranici části', function () {
    // 66 + 2 > 67 a 2 + 66 > 67: tři části; naivní dělení po 67 jednotkách by dalo 2.
    expect(SmsParts::count(str_repeat('ě', 66).'😀'.str_repeat('ě', 66)))->toBe(3);
});

// Posun stránky má jméno: řídicí znak v názvu případu rozbije XML výstupu JUnit při slučování paralelního běhu.
it('každý znak rozšířené tabulky GSM zabere dva septety', function (string $character) {
    // 80 × 2 = 160 septetů je jedna SMS, 81 × 2 = 162 už dvě.
    expect(SmsParts::count(str_repeat($character, 80)))->toBe(1)
        ->and(SmsParts::count(str_repeat($character, 81)))->toBe(2);
})->with(['form feed' => "\f", '^', '{', '}', '\\', '[', '~', ']', '|', '€']);

it('vybrané základní znaky GSM nepřepnou do UCS-2', function (string $character) {
    expect(SmsParts::count(str_repeat($character, 160)))->toBe(1)
        ->and(SmsParts::count(str_repeat($character, 161)))->toBe(2);
})->with(['é', 'ä', '£', "\n", '@', 'Ü']);

it('nesmyslně velká cena se zahodí a rozumná horní mez projde', function () {
    expect(ProviderUsage::priceMicro('99999999999999'))->toBeNull()
        ->and(ProviderUsage::priceMicro('999999999.99'))->toBe(999_999_999_990_000);
});
