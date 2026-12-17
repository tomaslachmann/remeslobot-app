<?php

namespace Tests\Support\Dictation;

use App\Domain\Ai\FakeModel;
use App\Domain\PriceList\PriceListItemOrigin;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

/** Diktát položky ceníku s fake modelem: řádky, volba u otázky a vstup návrhu „Změň ceník“; hodnoty řádků dává {@see PreviewBlocks}. */
final class ItemDictations
{
    /**
     * Diktát položky ceníku s řádky `$rows` (každý pole → hodnota) ve dvou oknech. Vrátí odpověď konce. Hodnoty řádků
     * jsou, jak je drží blok (cena v haléřích); fake model cenu řekne v korunách, jak ji vrací model (#2059).
     *
     * @param  list<array<string, array<string, mixed>>>  $rows
     * @return TestResponse<Response>
     */
    public static function finished(TestCase $test, string $token, string $company, array $rows): TestResponse
    {
        $newRows = array_map(fn (int $i, array $values) => ['tmp_id' => "t{$i}", 'values' => array_map(fn (string $field, array $value) => ['field' => $field, 'value' => self::said($value)], array_keys($values), $values)], array_keys($rows), $rows);
        FakeModel::swap([DictationReplies::router('item', null), DictationReplies::withRows('item', ['new_rows' => $newRows]), DictationReplies::withRows('item')]);
        $id = DictationApi::started($test, $token, $company);
        DictationApi::window($test, $token, $company, $id, 1, ['vinyl'])->assertJsonPath('outcome', 'processed');
        DictationApi::window($test, $token, $company, $id, 2, ['vinyl', 'za tři sta osmdesát za metr'])->assertJsonPath('outcome', 'processed');

        return DictationApi::finish($test, $token, $company, $id)->assertOk();
    }

    /**
     * Hodnota bloku, jak ji vrací model: cena v korunách (38000 haléřů → 380, 38050 → 380.5). Převod je tu napsaný
     * zvlášť, ne přes aplikaci, aby test chytil chybu převodu v ní.
     *
     * @param  array<string, mixed>  $value
     * @return array<string, mixed>
     */
    private static function said(array $value): array
    {
        $amount = $value['amount'] ?? null;

        return ($value['kind'] ?? null) === 'price' && is_int($amount) ? array_replace($value, ['amount' => $amount % 100 === 0 ? intdiv($amount, 100) : $amount / 100]) : $value;
    }

    /**
     * Řádek s volnou položkou „baterie“ po 1 400 Kč za kus; `$overrides` pole nahradí, `null` ho vynechá.
     *
     * @param  array<string, array<string, mixed>|null>  $overrides
     * @return array<string, array<string, mixed>>
     */
    public static function freeRow(array $overrides = []): array
    {
        return array_filter([...['item' => PreviewBlocks::free('baterie'), 'unit' => PreviewBlocks::unit('piece'), 'price' => PreviewBlocks::price(140000)], ...$overrides]);
    }

    /**
     * Vstup návrhu „Změň ceník“ položky ve verzi `$version` (potvrzená je 2).
     *
     * @return array<string, mixed>
     */
    public static function change(string $itemId, int $price, int $version = 2): array
    {
        return ['type' => 'change_price_list_item_price', 'input' => ['item_id' => $itemId, 'expected_version' => $version, 'unit_price' => $price, 'origin' => PriceListItemOrigin::Dictation->value]];
    }

    /**
     * Odpověď na otázku `$index` konce `$finished` její možností `$option` (0 ceník, 1 jednorázově,
     * 2 změnit ceník u otázky k řečené ceně).
     *
     * @param  TestResponse<Response>  $finished
     * @return TestResponse<Response>
     */
    public static function choose(TestCase $test, string $token, string $company, TestResponse $finished, int $option, int $index = 0): TestResponse
    {
        $question = $finished->json("questions.{$index}");

        return DictationApi::answer($test, $token, $company, (string) $finished->json('id'), $question, $question['slots'][0], $question['options'][$option]);
    }
}
