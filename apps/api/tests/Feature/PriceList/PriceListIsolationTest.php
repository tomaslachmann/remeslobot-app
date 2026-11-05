<?php

use App\Domain\PriceList\Actions\ChangePriceListItemPrice;
use App\Domain\PriceList\Actions\ConfirmPriceListItem;
use App\Domain\PriceList\PriceListItemOrigin;
use App\Domain\PriceList\PriceListItemState;
use App\Domain\Units\Unit;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Actions\RunStatement;
use Tests\Support\Akce\VlozRadek;
use Tests\Support\CheckConstraints;
use Tests\Support\CompanyActions;
use Tests\Support\Firmy;
use Tests\Support\PriceList;

/*
 * Izolace firem u ceníku (ADR 0038) a databázové pojistky: RLS, akce cizí ID nevidí (404), CHECKy
 * se zmrazeným seznamem jsou v souladu s kódem.
 */

beforeEach(fn () => PriceList::acceptSignatures());

/** @return array<string, mixed> */
function priceListRow(string $company, array $overrides = []): array
{
    return [
        'id' => (string) Str::uuid7(),
        'company_id' => $company,
        'name' => 'Vinyl',
        'unit' => 'piece',
        'unit_price' => 100,
        'currency' => 'CZK',
        'price_basis' => 'net',
        'state' => 'unconfirmed',
        'origin' => 'manual',
        'created_at' => now(),
        'updated_at' => now(),
        ...$overrides,
    ];
}

it('firma A nezmění položku firmy B: jeho ID u ní neexistuje (404)', function (Closure $action) {
    [$a, $b] = Firmy::dve();
    $id = PriceList::item($b);

    expect(fn () => PriceList::run($a, $action($id), PriceList::SIGNED))->toThrow(ModelNotFoundException::class)
        ->and(PriceList::load($b, $id))->state->toBe(PriceListItemState::Unconfirmed)->unit_price->toBe(35000);
})->with([
    'potvrzení' => [fn (string $id) => new ConfirmPriceListItem($id, 1)],
    'změna ceny' => [fn (string $id) => new ChangePriceListItemPrice($id, 1, 38000, PriceListItemOrigin::Manual)],
]);

it('ID, které není UUID, je 404, ne chyba SQL', function () {
    $a = Firmy::vytvor('Hájek podlahy');

    expect(fn () => PriceList::run($a, new ConfirmPriceListItem('neni-uuid', 1), PriceList::SIGNED))->toThrow(ModelNotFoundException::class);
});

it('firma B položky firmy A nevidí', function () {
    [$a, $b] = Firmy::dve();
    $id = PriceList::confirmedItem($a);

    expect(CompanyActions::count($a, 'price_list_items'))->toBe(1)
        ->and(CompanyActions::count($b, 'price_list_items'))->toBe(0)
        ->and(fn () => PriceList::load($b, $id))->toThrow(ModelNotFoundException::class);
});

it('RLS: firma B nezapíše řádek s firmou A ani ho nezmění', function () {
    [$a, $b] = Firmy::dve();
    $id = PriceList::item($a);

    expect(fn () => PriceList::run($b, new VlozRadek('price_list_items', priceListRow($a->id))))->toThrow(QueryException::class, 'row-level security')
        ->and(PriceList::run($b, new RunStatement('update price_list_items set unit_price = 1 where id = ?', [$id]))->ok())->toBeTrue()
        ->and(PriceList::load($a, $id)->unit_price)->toBe(35000);
});

it('mimo akci nejde do ceníku zapsat', function () {
    $a = Firmy::vytvor('Hájek podlahy');

    expect(fn () => CompanyContext::run($a->id, fn () => DB::table('price_list_items')->insert(priceListRow($a->id))))->toThrow(QueryException::class);
});

it('CHECK jednotky, stavu a původu drží stejné hodnoty jako kód', function () {
    expect(CheckConstraints::values('price_list_items_unit_check'))->toEqualCanonicalizing(Unit::values())
        ->and(CheckConstraints::values('price_list_items_state_check'))->toEqualCanonicalizing(array_column(PriceListItemState::cases(), 'value'))
        ->and(CheckConstraints::values('price_list_items_origin_check'))->toEqualCanonicalizing(array_column(PriceListItemOrigin::cases(), 'value'));
});

it('databáze odmítne neplatný řádek i mimo kontrolu v akci', function (array $overrides, string $constraint) {
    $a = Firmy::vytvor('Hájek podlahy');

    expect(fn () => PriceList::run($a, new VlozRadek('price_list_items', priceListRow($a->id, $overrides))))->toThrow(QueryException::class, $constraint);
})->with([
    'cena nula' => [['unit_price' => 0], 'price_list_items_unit_price_check'],
    'jiná měna' => [['currency' => 'EUR'], 'price_list_items_currency_check'],
    'bm' => [['unit' => 'bm'], 'price_list_items_unit_check'],
    'neznámý stav' => [['state' => 'draft'], 'price_list_items_state_check'],
    'neznámý původ' => [['origin' => 'photo'], 'price_list_items_origin_check'],
    'prázdný název' => [['name' => ' '], 'price_list_items_name_check'],
    'základ mimo tvar' => [['price_basis' => 'Net!'], 'price_list_items_price_basis_check'],
    'sazba mimo tvar' => [['vat_code' => 'Standard!'], 'price_list_items_vat_code_check'],
]);
