<?php

use App\Domain\BusinessRegister\Ico;
use App\Domain\Company\Company;
use App\Domain\Company\Details\CompanyDetails;

/*
 * Kdy údaje firmy mění IČO nebo plátcovství DPH, a chtějí tak podpis (#1498, zakladatel 25. 11. 2026:
 * „Podpis jen DPH a IČO (Doporučeno)“). Obojí platí v obou směrech: přidání i odebrání.
 */

it('změnu IČO nebo plátcovství DPH pozná v obou směrech', function (?string $before, ?string $after, bool $payerBefore, bool $payerAfter, bool $changes) {
    $company = new Company;
    $company->ico = $before;
    $company->vat_payer = $payerBefore;
    $details = CompanyDetails::told('Jan Hájek', $after === null ? null : Ico::parse($after), $payerAfter ? 'CZ7801011234' : null, $payerAfter, null);

    expect($details->changesIdentityOf($company))->toBe($changes);
})->with([
    'firma s IČO, údaje bez IČO' => ['08812349', null, false, false, true],
    'firma bez IČO, údaje s IČO' => [null, '08812349', false, false, true],
    'jiné IČO' => ['08812349', '27074358', false, false, true],
    'stejné IČO' => ['08812349', '08812349', false, false, false],
    'bez IČO před i po' => [null, null, false, false, false],
    'neplátce → plátce' => ['08812349', '08812349', false, true, true],
    'plátce → neplátce' => ['08812349', '08812349', true, false, true],
    'plátce zůstane plátcem' => ['08812349', '08812349', true, true, false],
]);
