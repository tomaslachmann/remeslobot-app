<?php

use App\Domain\Crystallization\References\Reference;
use App\Domain\Crystallization\Values\Item\ItemValue;
use App\Domain\Crystallization\Values\Person\PersonValue;
use App\Domain\Dictation\Passes\DictationContext;
use Illuminate\Support\Str;
use Tests\Support\Actions\InsertRow;
use Tests\Support\Companies;
use Tests\Support\PriceList;

/*
 * Kontext okna diktátu (#25, TODO z #268): potvrzené položky s `item_id`, jednotkou a cenou k vyslovení (#2059). Jen
 * na jejich id smí hodnota od modelu odkazovat; nepotvrzená položka v kontextu není. Bez stropu:
 * zakladatel „neco orezavat mi neprijde dobre“, hledání pro velké firmy řeší #527.
 */

beforeEach(fn () => PriceList::acceptSignatures());

/** @return array<string, mixed> */
function dictationContextJson(string $prompt): array
{
    return json_decode(Str::after($prompt, "Kontext firmy:\n"), true, flags: JSON_THROW_ON_ERROR);
}

it('kontext nese potvrzené položky s id, jednotkou a cenou a jejich id jsou známá', function () {
    $a = Companies::create('Hájek podlahy');
    $confirmed = PriceList::confirmedItem($a, 'Pokládka vinylu', 35000);
    $unconfirmed = PriceList::item($a, 'Nepotvrzená lišta', 12000);

    [$prompt, $known] = app(DictationContext::class)->of($a->id);

    expect(dictationContextJson($prompt)['price_list'])->toBe([
        ['item_id' => $confirmed, 'name' => 'Pokládka vinylu', 'unit' => 'square_metre', 'unit_price' => '350 Kč/m²'],
    ])
        ->and($known->has(new Reference(ItemValue::NAME, $confirmed)))->toBeTrue()
        ->and($known->has(new Reference(ItemValue::NAME, $unconfirmed)))->toBeFalse()
        ->and($prompt)->not->toContain('Nepotvrzená lišta');
});

it('firma v kontextu nevidí ceník jiné firmy', function () {
    [$a, $b] = Companies::two();
    $other = PriceList::confirmedItem($b);

    [$prompt, $known] = app(DictationContext::class)->of($a->id);

    expect(dictationContextJson($prompt)['price_list'])->toBe([])
        ->and($known->has(new Reference(ItemValue::NAME, $other)))->toBeFalse();
});

it('u velké firmy se nic neusekne: celý potvrzený ceník a všichni lidé, naposledy změnění napřed', function () {
    $a = Companies::create('Hájek podlahy');
    $items = array_map(fn (int $i) => PriceList::row($a->id, [
        'name' => "Položka {$i}",
        'unit_price' => 100 + $i,
        'state' => 'confirmed',
        'updated_at' => now()->addMinutes($i),
    ]), range(1, 309));
    $people = array_map(fn (int $i) => [
        'id' => (string) Str::uuid7(),
        'company_id' => $a->id,
        'kind' => 'individual',
        'display_name' => "Člověk {$i}",
        'created_at' => now(),
        'updated_at' => now()->addMinutes($i),
    ], range(1, 206));
    PriceList::run($a, new InsertRow('price_list_items', $items));
    PriceList::run($a, new InsertRow('persons', $people));

    [$prompt, $known] = app(DictationContext::class)->of($a->id);
    $context = dictationContextJson($prompt);

    expect($context['price_list'])->toHaveCount(309)
        ->and($context['people'])->toHaveCount(206)
        ->and($context['price_list'][0]['name'])->toBe('Položka 309')
        ->and($context['people'][0]['name'])->toBe('Člověk 206')
        ->and($known->has(new Reference(ItemValue::NAME, $items[0]['id'])))->toBeTrue()
        ->and($known->has(new Reference(PersonValue::NAME, $people[0]['id'])))->toBeTrue();
});

it('id člověka v kontextu není známé jako položka a id položky jako člověk', function () {
    $a = Companies::create('Hájek podlahy');
    $item = PriceList::confirmedItem($a, 'Pokládka vinylu', 35000);
    $person = (string) Str::uuid7();
    PriceList::run($a, new InsertRow('persons', [[
        'id' => $person, 'company_id' => $a->id, 'kind' => 'individual', 'display_name' => 'Novák', 'created_at' => now(), 'updated_at' => now(),
    ]]));

    [, $known] = app(DictationContext::class)->of($a->id);

    expect($known->has(new Reference(PersonValue::NAME, $person)))->toBeTrue()
        ->and($known->has(new Reference(ItemValue::NAME, $person)))->toBeFalse()
        ->and($known->has(new Reference(ItemValue::NAME, $item)))->toBeTrue()
        ->and($known->has(new Reference(PersonValue::NAME, $item)))->toBeFalse();
});
