<?php

namespace App\Domain\Assistant\Context\Dossier\Subjects\Company;

use App\Domain\Company\Company;
use App\Domain\People\Person;
use App\Domain\PriceList\PriceListItem;

/**
 * Co Bára o firmě už ví (#76, první ráno po seznámení, návrh 30h): odkud má údaje firmy, kolik potvrzených položek
 * má ceník a kolik lidí zná. Obor a region tu nejsou: nese je každé volání za firmu (`TurnContext::companyBrief()`). První ráno je Šuplík skoro prázdný a Bára nic nepředstírá: řekne,
 * co už ví, a to musí mít z dat, ne od oka. Jen počty a údaje firmy, žádná jména lidí. Zakázky a termíny nese
 * zbytek složky firmy. Čte ve firmě z `CompanyContext::run()` volajícího.
 *
 * `registry_entry` říká, zda firma má údaj o zápisu v rejstříku pro doklad (#1473); bez něj se doklad vystaví
 * bez něj. TODO(#1499): stejná informace v kontextu tahu řemeslníka, ať se na chybějící údaj doptá sám.
 */
final readonly class KnownSoFar
{
    /**
     * @return array{company_details: string|null, ico: bool, price_list_items: int, people: int, registry_entry: bool}
     */
    public function of(Company $company): array
    {
        return [
            // `register` jsou údaje potvrzené z registru (ARES), `manual` je řekl řemeslník sám, `null` zatím žádné.
            'company_details' => $company->details_source?->value,
            'ico' => $company->ico !== null,
            'price_list_items' => PriceListItem::confirmed()->count(),
            'people' => Person::query()->count(),
            'registry_entry' => $company->registry_entry !== null,
        ];
    }
}
