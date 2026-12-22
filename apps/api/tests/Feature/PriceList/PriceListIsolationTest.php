<?php

use App\Domain\Documents\PriceBases\PriceBases;
use App\Domain\PriceList\Actions\ChangePriceListItemPrice;
use App\Domain\PriceList\Actions\ConfirmPriceListItem;
use App\Domain\PriceList\PriceListItem;
use App\Domain\PriceList\PriceListItemOrigin;
use App\Domain\PriceList\PriceListItemState;
use App\Domain\Units\Unit;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\Actions\InsertRow;
use Tests\Support\Actions\RunStatement;
use Tests\Support\CheckConstraints;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\PriceList;

/*
 * Izolace firem u ceníku (ADR 0038) a databázové pojistky: RLS, akce cizí ID nevidí (404), CHECKy
 * se zmrazeným seznamem jsou v souladu s kódem.
 */

beforeEach(fn () => PriceList::acceptSignatures());

it('firma A nezmění položku firmy B: jeho ID u ní neexistuje (404)', function (Closure $action) {
    [$a, $b] = Companies::two();
    $id = PriceList::item($b);

    expect(fn () => PriceList::run($a, $action($id), PriceList::SIGNED))->toThrow(ModelNotFoundException::class)
        ->and(PriceList::load($b, $id))->state->toBe(PriceListItemState::Unconfirmed)->unit_price->toBe(35000);
})->with([
    'potvrzení' => [fn (string $id) => ConfirmPriceListItem::direct($id, 1)],
    'změna ceny' => [fn (string $id) => ChangePriceListItemPrice::direct($id, 1, 38000, PriceListItemOrigin::Manual)],
]);

it('ID, které není UUID, je 404, ne chyba SQL', function () {
    $a = Companies::create('Hájek podlahy');

    expect(fn () => PriceList::run($a, ConfirmPriceListItem::direct('neni-uuid', 1), PriceList::SIGNED))->toThrow(ModelNotFoundException::class);
});

it('firma B položky firmy A nevidí', function () {
    [$a, $b] = Companies::two();
    $id = PriceList::confirmedItem($a);

    expect(CompanyActions::count($a, 'price_list_items'))->toBe(1)
        ->and(CompanyActions::count($b, 'price_list_items'))->toBe(0)
        ->and(fn () => PriceList::load($b, $id))->toThrow(ModelNotFoundException::class);
});

it('RLS: firma B nezapíše řádek s firmou A ani ho nezmění', function () {
    [$a, $b] = Companies::two();
    $id = PriceList::item($a);

    expect(fn () => PriceList::run($b, new InsertRow('price_list_items', PriceList::row($a->id))))->toThrow(QueryException::class, 'row-level security')
        ->and(PriceList::run($b, new RunStatement('update price_list_items set unit_price = 1 where id = ?', [$id]))->ok())->toBeTrue()
        ->and(PriceList::load($a, $id)->unit_price)->toBe(35000);
});

it('mimo akci nejde do ceníku zapsat', function () {
    $a = Companies::create('Hájek podlahy');

    expect(fn () => CompanyContext::run($a->id, fn () => DB::table('price_list_items')->insert(PriceList::row($a->id))))->toThrow(QueryException::class);
});

it('CHECK jednotky, stavu a původu drží stejné hodnoty jako kód', function () {
    expect(CheckConstraints::values('price_list_items_unit_check'))->toEqualCanonicalizing(Unit::values())
        ->and(CheckConstraints::values('price_list_items_state_check'))->toEqualCanonicalizing(array_column(PriceListItemState::cases(), 'value'))
        ->and(CheckConstraints::values('price_list_items_origin_check'))->toEqualCanonicalizing(array_column(PriceListItemOrigin::cases(), 'value'));
});

it('databáze odmítne neplatný řádek i mimo kontrolu v akci', function (array $overrides, string $constraint) {
    $a = Companies::create('Hájek podlahy');

    expect(fn () => PriceList::run($a, new InsertRow('price_list_items', PriceList::row($a->id, $overrides))))->toThrow(QueryException::class, $constraint);
})->with([
    'záporná cena' => [['unit_price' => -1], 'price_list_items_unit_price_check'],
    'cena nad 2^53 − 1' => [['unit_price' => PriceListItem::MAX_PRICE + 1], 'price_list_items_unit_price_check'],
    'jiná měna' => [['currency' => 'EUR'], 'price_list_items_currency_check'],
    'bm' => [['unit' => 'bm'], 'price_list_items_unit_check'],
    'neznámý stav' => [['state' => 'draft'], 'price_list_items_state_check'],
    'neznámý původ' => [['origin' => 'unknown'], 'price_list_items_origin_check'],
    'prázdný název' => [['name' => ' '], 'price_list_items_name_check'],
    'dlouhý název' => [['name' => str_repeat('š', 201)], 'price_list_items_name_check'],
    'verze nula' => [['version' => 0], 'price_list_items_version_check'],
    'sazba mimo tvar' => [['vat_code' => 'Standard!'], 'price_list_items_vat_code_check'],
]);

it('databáze drží unikát názvu a jednotky ve firmě i mimo akci', function () {
    [$a, $b] = Companies::two();
    PriceList::run($a, new InsertRow('price_list_items', PriceList::row($a->id)));

    expect(fn () => PriceList::run($a, new InsertRow('price_list_items', PriceList::row($a->id, ['state' => 'confirmed']))))->toThrow(QueryException::class, 'unique')
        ->and(PriceList::run($b, new InsertRow('price_list_items', PriceList::row($b->id)))->ok())->toBeTrue();
});

it('základ ceny je jeden na firmu: výchozí net a CHECK v souladu s registrem', function () {
    $a = Companies::create('Hájek podlahy');

    expect(Companies::find($a->id)->price_basis)->toBe('net')
        ->and(PriceBases::registered()->find('net'))->not->toBeNull()
        ->and(CheckConstraints::values('companies_price_basis_check'))->toEqualCanonicalizing(PriceBases::registered()->names())
        ->and(fn () => PriceList::run($a, new RunStatement("update companies set price_basis = 'brutto' where id = ?", [$a->id])))->toThrow(QueryException::class, 'companies_price_basis_check')
        ->and(Schema::hasColumn('price_list_items', 'price_basis'))->toBeFalse();
});
