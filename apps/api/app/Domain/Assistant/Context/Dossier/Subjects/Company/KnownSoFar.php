<?php

namespace App\Domain\Assistant\Context\Dossier\Subjects\Company;

use App\Domain\Company\Company;
use App\Domain\People\Person;
use App\Domain\PriceList\PriceListItem;

/**
 * Co Bára o firmě už ví (#76, první ráno po seznámení, návrh 30h): odkud má údaje firmy, obor, region, kolik
 * potvrzených položek má ceník a kolik lidí zná. První ráno je Šuplík skoro prázdný a Bára nic nepředstírá: řekne,
 * co už ví, a to musí mít z dat, ne od oka. Jen počty a údaje firmy, žádná jména lidí. Zakázky a termíny nese
 * zbytek složky firmy. Čte ve firmě z `CompanyContext::run()` volajícího.
 */
final readonly class KnownSoFar
{
    /**
     * @return array{company_details: string|null, ico: bool, trade?: string, region?: string, price_list_items: int, people: int}
     */
    public function of(Company $company): array
    {
        return [
            // `register` jsou údaje potvrzené z registru (ARES), `manual` je řekl řemeslník sám, `null` zatím žádné.
            'company_details' => $company->details_source?->value,
            'ico' => $company->ico !== null,
            ...($company->trade === null ? [] : ['trade' => $company->trade]),
            ...($company->region === null ? [] : ['region' => $company->region]),
            'price_list_items' => PriceListItem::confirmed()->count(),
            'people' => Person::query()->count(),
        ];
    }
}
