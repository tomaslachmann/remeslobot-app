<?php

use App\Domain\Documents\Drafts\Pairing\UniquePairs;

/*
 * Jednoznačné párování položek (#524, #1464): pár jen, když je podle klíče jediný na obou stranách.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | klíč má dvě poslané položky, další klíč jednu | rozhodne další klíč |
 * | klíč mají dvě uložené položky (i ta, která protějšek nehledá) | nepáruje se |
 * | spárování jedné udělá klíč jiné jedinečným | spáruje se v dalším průchodu |
 */

$name = fn (object $line): string => $line->name;
$priced = fn (object $line): string => "{$line->name} {$line->price}";
$line = fn (string $name, int $price): object => (object) ['name' => $name, 'price' => $price];

it('pár je jen jediný na obou stranách', function (array $wanted, array $rivals, array $offered, array $expected) use ($name, $priced, $line) {
    $lines = fn (array $all): array => array_map(fn (array $one) => $line(...$one), $all);

    expect(UniquePairs::of($lines($wanted), $lines($rivals), $lines($offered), [$name, $priced]))->toBe($expected);
})->with([
    'dvě poslané, rozhodne cena' => [[['A', 1]], [], [['A', 2], ['A', 1]], [0 => 1]],
    'dvě poslané bez rozlišení' => [[['A', 1]], [], [['A', 2], ['A', 3]], []],
    'stejná uložená, která nehledá' => [[['A', 1]], [['A', 1]], [['A', 1]], []],
    'další průchod' => [[['A', 1], ['A', 2]], [], [['A', 3], ['A', 2]], [1 => 1, 0 => 0]],
]);
