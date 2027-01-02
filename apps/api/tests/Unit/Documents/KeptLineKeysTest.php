<?php

use App\Domain\Documents\Drafts\DraftLine;
use App\Domain\Documents\Drafts\Keys\KeptLineKeys;
use App\Domain\Units\Unit;

/*
 * Klíč řádku položky konceptu faktury při úpravě úplným seznamem bez klíčů (#2563): sleva na položku se drží klíčem,
 * takže položka, která v konceptu zůstává, si ho musí podržet, a cizí položka ho dostat nesmí.
 * Koncept: Obklad 20 m² × 350 (klíč 1), Montáž 10 h × 100 (klíč 2), Lišty 1 × 500 (bez klíče, přidaná k faktuře).
 *
 * | Úprava | Klíče po ní |
 * |---|---|
 * | stejný seznam | 1, 2, – |
 * | stejné položky v jiném pořadí | jdou s položkami |
 * | obklad na svém místě s jinou cenou a množstvím | 1 zůstane |
 * | obklad posunutý a zároveň změněný, název jen jednou | 1 zůstane |
 * | obklad přejmenovaný na svém místě | 1 zmizí (jiný název je jiná položka) |
 * | obklad pryč, na jeho místě montáž | montáž má 2, klíč 1 nedostane nikdo |
 * | dva „Obklad“ po úpravě za tutéž cenu, dohromady nejvýš 20 m² | rozdělená položka, 1 mají oba |
 * | dva „Obklad“ po úpravě, oba jiné než uložený, s jinou cenou nebo dohromady víc | rozdělení to není; klíč jen podle místa a názvu |
 * | dva stejné „Obklad“, uložený stál první / druhý | klíč zůstane na jeho místě |
 * | dva „Obklad“ před úpravou i po ní, ten s klíčem změněný na svém místě | klíč zůstane na místě (stejné místo a název) |
 * | položka s klíčem ve vstupu (z nabídky) | klíč se jinam nepřidělí podruhé |
 */

function keptLine(string $name, string $quantity, int $price, ?int $key = null, Unit $unit = Unit::Piece): DraftLine
{
    return new DraftLine($name, $quantity, $unit, $price, null, 'said', key: $key);
}

/** @return list<DraftLine> */
function keptStored(): array
{
    return [keptLine('Obklad', '20.000', 35000, 1), keptLine('Montáž', '10.000', 10000, 2), keptLine('Lišty', '1.000', 50000)];
}

it('položka, která v konceptu zůstává, si klíč řádku podrží a cizí ho nedostane', function (array $sent, array $keys) {
    $lines = KeptLineKeys::onto(keptStored(), $sent);

    expect(array_map(fn (DraftLine $line) => $line->key, $lines))->toBe($keys)
        // Položky samotné se nemění, jen klíč.
        ->and(array_map(fn (DraftLine $line, DraftLine $given) => $line->changedFields($given), $lines, $sent))->each->toBe([]);
})->with([
    'stejný seznam' => [[keptLine('Obklad', '20', 35000), keptLine('Montáž', '10', 10000), keptLine('Lišty', '1', 50000)], [1, 2, null]],
    'jiné pořadí' => [[keptLine('Lišty', '1', 50000), keptLine('Montáž', '10', 10000), keptLine('Obklad', '20', 35000)], [null, 2, 1]],
    'jiná cena a množství na místě' => [[keptLine('Obklad', '30', 40000), keptLine('Montáž', '10', 10000), keptLine('Lišty', '1', 50000)], [1, 2, null]],
    'posunutá a změněná, název jen jednou' => [[keptLine('Doprava', '1', 30000), keptLine('Obklad', '30', 35000), keptLine('Montáž', '10', 10000), keptLine('Lišty', '1', 50000)], [null, 1, 2, null]],
    'přejmenovaná na místě' => [[keptLine('Dlažba', '20', 35000), keptLine('Montáž', '10', 10000), keptLine('Lišty', '1', 50000)], [null, 2, null]],
    'obklad pryč, na jeho místě montáž' => [[keptLine('Montáž', '10', 10000), keptLine('Lišty', '1', 50000)], [2, null]],
    'dva změněné obklady' => [[keptLine('Montáž', '10', 10000), keptLine('Obklad', '5', 35000), keptLine('Obklad', '15', 35000)], [2, 1, 1]],
    'obklad rozdělený na dvě části a každá stojí jinak' => [[keptLine('Montáž', '10', 10000), keptLine('Obklad', '5', 35000), keptLine('Obklad', '15', 40000)], [2, null, null]],
    'obklad na svém místě a vedle něj další, dohromady víc' => [[keptLine('Obklad', '15', 35000), keptLine('Obklad', '5.001', 35000)], [1, null]],
    'fakturuje se jen část, na dvou řádcích' => [[keptLine('Obklad', '5', 35000), keptLine('Obklad', '5', 35000)], [1, 1]],
    'jen jeden z poslaných dostane klíč' => [[keptLine('Obklad', '20', 35000), keptLine('Obklad', '20', 35000)], [1, null]],
]);

it('dvě stejné položky: klíč zůstane na místě, kde uložená položka stála', function () {
    $stored = [keptLine('Obklad', '20.000', 35000), keptLine('Obklad', '20.000', 35000, 4)];

    $lines = KeptLineKeys::onto($stored, [keptLine('Obklad', '20', 35000), keptLine('Obklad', '20', 35000)]);

    expect(array_map(fn (DraftLine $line) => $line->key, $lines))->toBe([null, 4]);
});

it('rozdělená položka zůstane rozdělená i po další úpravě a zase ji jde spojit', function (array $sent, array $keys) {
    $stored = [keptLine('Obklad', '10.000', 35000, 1), keptLine('Montáž', '10.000', 10000, 2), keptLine('Obklad', '10.000', 35000, 1)];

    expect(array_map(fn (DraftLine $line) => $line->key, KeptLineKeys::onto($stored, $sent)))->toBe($keys);
})->with([
    'jiné dělení' => [[keptLine('Obklad', '12', 35000), keptLine('Obklad', '8', 35000), keptLine('Montáž', '10', 10000)], [1, 1, 2]],
    'na tři části' => [[keptLine('Obklad', '5', 35000), keptLine('Obklad', '5', 35000), keptLine('Obklad', '10', 35000)], [1, 1, 1]],
    'spojená' => [[keptLine('Obklad', '20', 35000), keptLine('Montáž', '10', 10000)], [1, 2]],
    'obklad navíc' => [[keptLine('Obklad', '10', 35000), keptLine('Montáž', '10', 10000), keptLine('Obklad', '10', 35000), keptLine('Obklad', '1', 35000)], [1, 2, 1, null]],
]);

it('klíč, který položka nese ve vstupu, se jiné položce podruhé nepřidělí', function () {
    // Faktura z nabídky: položky přijdou s klíči nabídky; nadiktovaná „Obklad“ bez klíče je jiná položka.
    $lines = KeptLineKeys::onto(keptStored(), [keptLine('Obklad nový', '20', 35000, 1), keptLine('Obklad', '20', 35000), keptLine('Montáž', '10', 10000)]);

    expect(array_map(fn (DraftLine $line) => $line->key, $lines))->toBe([1, null, 2]);
});

it('dvě položky téhož názvu, ta s klíčem se změní na svém místě: klíč drží místo a název', function () {
    $stored = [keptLine('Obklad', '20.000', 35000, 1), keptLine('Obklad', '5.000', 40000)];

    $lines = KeptLineKeys::onto($stored, [keptLine('Obklad', '30', 35000), keptLine('Obklad', '5', 40000)]);

    expect(array_map(fn (DraftLine $line) => $line->key, $lines))->toBe([1, null]);
});

it('klíč dostane jen zbylá položka za zbylou: přiřazená se podruhé nepočítá', function (array $stored, array $sent, array $keys) {
    expect(array_map(fn (DraftLine $line) => $line->key, KeptLineKeys::onto($stored, $sent)))->toBe($keys);
})->with([
    'dvě stejné uložené, poslaná jedna' => [[keptLine('Obklad', '20.000', 35000, 1), keptLine('Obklad', '20.000', 35000, 2)], [keptLine('Obklad', '20', 35000)], [1]],
    'nezměněná posunutá si drží svůj klíč, ne klíč položky, na jejímž místě stojí' => [[keptLine('Obklad', '20.000', 35000, 1), keptLine('Obklad', '10.000', 35000, 2)], [keptLine('Obklad', '10', 35000), keptLine('Obklad', '5', 35000)], [2, 1]],
    'po přiřazení nezměněné je název jediný' => [
        [keptLine('Práce', '1.000', 100000, 1), keptLine('Práce', '2.000', 50000, 2), keptLine('Materiál', '1.000', 30000, 3)],
        [keptLine('Práce', '1', 100000), keptLine('Materiál', '1', 30000), keptLine('Práce', '3', 50000)],
        [1, 3, 2],
    ],
    'posunutá a změněná, vedle ní zmizela stejnojmenná bez klíče' => [[keptLine('Obklad', '20.000', 35000, 1), keptLine('Obklad', '5.000', 40000)], [keptLine('Doprava', '1', 30000), keptLine('Montáž', '1', 1000), keptLine('Obklad', '7', 36000)], [null, null, null]],
    'dvě stejnojmenné, obě změněné na svém místě' => [[keptLine('Práce', '1.000', 100000, 1), keptLine('Práce', '2.000', 50000, 2)], [keptLine('Práce', '1', 110000), keptLine('Práce', '2', 60000)], [1, 2]],
    'stejná na svém místě má přednost před dřívější uloženou' => [[keptLine('Obklad', '20.000', 35000, 1), keptLine('Obklad', '20.000', 35000)], [keptLine('Montáž', '1', 1000), keptLine('Obklad', '20', 35000)], [null, null]],
]);

it('položka se zdrojem převzatým od uložené si svůj klíč nechá', function () {
    $receipt = new DraftLine('Lepidlo', '1.000', Unit::Piece, 100, null, 'said', sourceCostId: 'cost', sourceReceiptLineId: 'line');

    expect(keptLine('Lepidlo', '1.000', 100, 4)->withSourceOf($receipt)->key)->toBe(4);
});
