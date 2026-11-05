<?php

use App\Domain\Dictation\Passes\DictationContext;
use Illuminate\Support\Str;
use Tests\Support\Akce\VlozRadek;
use Tests\Support\Firmy;
use Tests\Support\PriceList;

/*
 * Kontext okna diktátu (#25, TODO z #268): potvrzené položky s `item_id`, jednotkou a cenou. Jen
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

it('u velké firmy se nic neusekne: celý potvrzený ceník a všichni lidé, naposledy změnění napřed', function () {
    $a = Firmy::vytvor('Hájek podlahy');
    $items = array_map(fn (int $i) => [
        'id' => (string) Str::uuid7(),
        'company_id' => $a->id,
        'name' => "Položka {$i}",
        'unit' => 'piece',
        'unit_price' => 100 + $i,
        'currency' => 'CZK',
        'state' => 'confirmed',
        'origin' => 'manual',
        'created_at' => now(),
        'updated_at' => now()->addMinutes($i),
    ], range(1, 309));
    $people = array_map(fn (int $i) => [
        'id' => (string) Str::uuid7(),
        'company_id' => $a->id,
        'kind' => 'individual',
        'display_name' => "Člověk {$i}",
        'created_at' => now(),
        'updated_at' => now()->addMinutes($i),
    ], range(1, 206));
    PriceList::run($a, new VlozRadek('price_list_items', $items));
    PriceList::run($a, new VlozRadek('persons', $people));

    [$prompt, $known] = app(DictationContext::class)->of($a->id);
    $context = dictationContextJson($prompt);

    expect($context['price_list'])->toHaveCount(309)
        ->and($context['people'])->toHaveCount(206)
        ->and($context['price_list'][0]['name'])->toBe('Položka 309')
        ->and($context['people'][0]['name'])->toBe('Člověk 206')
        ->and($known->has($items[0]['id']))->toBeTrue()
        ->and($known->has($people[0]['id']))->toBeTrue();
});
