<?php

use App\Domain\Company\Company;
use App\Domain\Crystallization\References\Reference;
use App\Domain\Crystallization\Values\Item\ItemValue;
use App\Domain\Crystallization\Values\Person\PersonValue;
use App\Domain\Dictation\Preview\CompanyPrices;
use App\Domain\Dictation\Preview\Totals;
use App\Support\Tenancy\CompanyContext;
use Tests\Support\Actions\RunStatement;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Dictation\PreviewBlocks as P;
use Tests\Support\PriceList;

/*
 * Ceny firmy pro náhled částek (#115) z databáze: z potvrzeného ceníku jen vlastní firmy jen položky,
 * na které blok odkazuje, základ ceny a plátcovství firmy (`companies.price_basis`, `vat_payer`), dnešek firmy a sazby z `vat_rates`.
 */

beforeEach(fn () => PriceList::acceptSignatures());

function payer(Company $company, string $basis): void
{
    PriceList::run($company, new RunStatement('update companies set vat_payer = true, price_basis = ? where id = ?', [$basis, $company->id]));
}

/** @return list<Reference> */
function itemReferences(string ...$ids): array
{
    return array_values(array_map(fn (string $id) => new Reference(ItemValue::NAME, $id), $ids));
}

function confirmedVatItem(Company $company, string $name): string
{
    $id = CompanyActions::string(PriceList::add($company, $name, vatCode: 'standard')->data['item_id'] ?? null, 'Položka nevznikla.');
    PriceList::confirm($company, $id);

    return $id;
}

it('náhled bere základ ceny a plátcovství firmy a jen její potvrzený ceník', function () {
    [$a, $b] = Companies::two();
    payer($a, 'gross');
    payer($b, 'net');
    $vinyl = confirmedVatItem($a, 'Pokládka vinylu');
    $draft = CompanyActions::string(PriceList::add($a, 'Lišty', vatCode: 'standard')->data['item_id'] ?? null, 'Položka nevznikla.');
    $foreign = confirmedVatItem($b, 'Pokládka vinylu');

    $preview = CompanyContext::run($a->id, fn () => app(Totals::class)->preview(P::block([
        'r1' => ['item' => P::listed($vinyl), 'quantity' => P::quantity(20)],
        'r2' => ['item' => P::listed($draft), 'quantity' => P::quantity(20)],
        'r3' => ['item' => P::listed($foreign), 'quantity' => P::quantity(20)],
    ]), CompanyPrices::current(itemReferences($vinyl, $draft, $foreign))));

    // 20 × 350 Kč s DPH: výpočet shora, celkem 7 000 Kč (golden fixture `payer-gross` má 400 Kč).
    expect($preview->rows)->toBe(['r1'])
        ->and($preview->unknownRows)->toBe(['r2', 'r3'])
        ->and($preview->totals->total)->toBe(700000)
        ->and($preview->totals->vat)->toBe(121488);
});

it('ceny firmy nesou její dnešek, základ ceny a plátcovství', function () {
    $company = Companies::create('Hájek podlahy');

    $prices = CompanyContext::run($company->id, fn () => [CompanyPrices::current([]), Company::current()->today()]);

    expect($prices[0]->priceBasis)->toBe('net')
        ->and($prices[0]->vatPayer)->toBeFalse()
        ->and($prices[0]->freeItemVatCode)->toBeNull()
        ->and($prices[0]->taxableDate)->toEqual($prices[1]);
});

it('volná položka plátce dostane výchozí sazbu firmy, základní', function () {
    $company = Companies::create('Hájek podlahy');
    payer($company, 'net');

    expect(CompanyContext::run($company->id, fn () => CompanyPrices::current([]))->freeItemVatCode)->toBe('standard');
});

it('z ceníku načte jen položky, na které blok odkazuje, a odkaz jinam nečte', function () {
    $company = Companies::create('Hájek podlahy');
    payer($company, 'net');
    $vinyl = confirmedVatItem($company, 'Pokládka vinylu');
    $skirting = confirmedVatItem($company, 'Lišty');

    $prices = CompanyContext::run($company->id, fn () => CompanyPrices::current([...itemReferences($vinyl), new Reference(PersonValue::NAME, $skirting)]));

    expect($prices->item(new Reference(ItemValue::NAME, $vinyl))?->id)->toBe($vinyl)
        ->and($prices->item(new Reference(ItemValue::NAME, $skirting)))->toBeNull();
});
