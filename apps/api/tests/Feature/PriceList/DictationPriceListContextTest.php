<?php

use App\Domain\Dictation\Passes\DictationContext;
use Illuminate\Support\Str;
use Tests\Support\Akce\VlozRadek;
use Tests\Support\Firmy;
use Tests\Support\PriceList;

/*
 * Kontext okna diktátu (#25, TODO z #268): potvrzené položky s `item_id`, jednotkou a cenou. Jen
 * na jejich id smí hodnota od modelu odkazovat; nepotvrzená položka v kontextu není.
 */

beforeEach(fn () => PriceList::acceptSignatures());

/** @return array<string, mixed> */
function dictationContextJson(string $prompt): array
{
    return json_decode(Str::after($prompt, "Kontext firmy:\n"), true, flags: JSON_THROW_ON_ERROR);
}

it('kontext nese potvrzené položky s id, jednotkou a cenou a jejich id jsou známá', function () {
    $a = Firmy::vytvor('Hájek podlahy');
    $confirmed = PriceList::confirmedItem($a, 'Pokládka vinylu', 35000);
    $unconfirmed = PriceList::item($a, 'Nepotvrzená lišta', 12000);

    [$prompt, $known] = app(DictationContext::class)->of($a->id);

    expect(dictationContextJson($prompt)['price_list'])->toBe([
        ['item_id' => $confirmed, 'name' => 'Pokládka vinylu', 'unit' => 'square_metre', 'unit_price_hellers' => 35000],
    ])
        ->and($known->has($confirmed))->toBeTrue()
        ->and($known->has($unconfirmed))->toBeFalse()
        ->and($prompt)->not->toContain('Nepotvrzená lišta');
});

it('firma v kontextu nevidí ceník jiné firmy', function () {
    [$a, $b] = Firmy::dve();
    $other = PriceList::confirmedItem($b);

    [$prompt, $known] = app(DictationContext::class)->of($a->id);

    expect(dictationContextJson($prompt)['price_list'])->toBe([])
        ->and($known->has($other))->toBeFalse();
});

it('do kontextu jde nejvýš limit položek, naposledy změněné napřed', function () {
    $a = Firmy::vytvor('Hájek podlahy');
    $rows = array_map(fn (int $i) => [
        'id' => (string) Str::uuid7(),
        'company_id' => $a->id,
        'name' => "Položka {$i}",
        'unit' => 'piece',
        'unit_price' => 100 + $i,
        'currency' => 'CZK',
        'price_basis' => 'net',
        'state' => 'confirmed',
        'origin' => 'manual',
        'created_at' => now(),
        'updated_at' => now()->addMinutes($i),
    ], range(1, DictationContext::PRICE_LIST_ITEMS + 1));
    PriceList::run($a, new VlozRadek('price_list_items', $rows));

    [$prompt, $known] = app(DictationContext::class)->of($a->id);
    $items = dictationContextJson($prompt)['price_list'];

    expect($items)->toHaveCount(DictationContext::PRICE_LIST_ITEMS)
        ->and($items[0]['name'])->toBe('Položka '.(DictationContext::PRICE_LIST_ITEMS + 1))
        ->and($known->has($rows[0]['id']))->toBeFalse();
});
