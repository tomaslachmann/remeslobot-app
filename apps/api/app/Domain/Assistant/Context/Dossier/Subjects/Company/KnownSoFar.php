<?php

namespace App\Domain\Assistant\Context\Dossier\Subjects\Company;

use App\Domain\Calendar\CalendarSettings;
use App\Domain\Company\BankAccounts\BankAccount;
use App\Domain\Company\Company;
use App\Domain\People\Person;
use App\Domain\PriceList\PriceListItem;
use App\Domain\Rules\Kinds\Free\FreeKind;
use App\Domain\Rules\RuleInEffect;
use App\Domain\Rules\RuleOrigin;
use App\Domain\Rules\RulesInEffect;
use App\Domain\Rules\Scopes\Company\CompanyScopeType;

/**
 * Co Bára o firmě už ví (#76, první ráno po seznámení, návrh 30h): odkud má údaje firmy, kolik potvrzených položek
 * má ceník a kolik lidí zná. Obor a region tu nejsou: nese je každé volání za firmu (`TurnContext::companyBrief()`). První ráno je Šuplík skoro prázdný a Bára nic nepředstírá: řekne,
 * co už ví, a to musí mít z dat, ne od oka. Jen počty a údaje firmy, žádná jména lidí. Zakázky a termíny nese
 * zbytek složky firmy. Čte ve firmě z `CompanyContext::run()` volajícího.
 *
 * `registry_entry` říká, zda firma má údaj o zápisu v rejstříku pro doklad (#1473); bez něj se doklad vystaví
 * bez něj. Stejná data má i tah řemeslníka (`TradesmanMode::context()`, #1499), ať se na chybějící údaj doptá sám.
 *
 * `bank_accounts` a `default_bank_account` (#1557) říkají, kolik účtů firma má a jestli má výchozí: bez něj faktura
 * převodem neprojde. Čísla účtů tu nejsou, ty Bára přečte nástrojem `list_bank_accounts`.
 *
 * `price_list_vat_mismatch` (#525) je počet potvrzených položek, kterým po změně plátcovství nesedí sazba
 * ({@see PriceListItem::fitsVatPayer()}): zákazník je neuslyší a Bára nabídne opravu sazby (`edit_price_list_item`).
 *
 * `price_basis` (#526) je základ cen v ceníku plátce (jméno modulu z `PriceBases`: `net` bez DPH, `gross` s DPH), ať Bára
 * na „mám ceny s DPH, nebo bez?“ odpoví z dat; neplátce se netýká, proto `null`.
 *
 * Co Bára od řemeslníka ještě nemá (#1647): `assistant_pair` (vybrala se dvojice jméno a hlas; `companies.assistant_voice` je klíč dvojice, {@see \App\Domain\Company\Actions\ChooseAssistantPair}), `working_hours` (firma má
 * pracovní dobu, podle ní nabízí volné časy), `free_agreements` (kolik volných dohod platí pro celou firmu; mezi ně patří i to,
 * co chce řemeslník vědět od zákazníků, než zavolá nebo vyjede) a `template_agreements` (firma má dohodu z šablony oboru).
 * Jen ano/ne a počty. Obor a region tu nejsou, nese je každé volání za firmu. Údaje o členovi nese {@see KnownAboutMember}.
 */
final readonly class KnownSoFar
{
    public function __construct(private RulesInEffect $rules) {}

    /**
     * @return array{company_details: string|null, ico: bool, price_list_items: int, people: int, registry_entry: bool, bank_accounts: int, default_bank_account: bool, price_list_vat_mismatch: int, price_basis: string|null, assistant_pair: bool, working_hours: bool, free_agreements: int, template_agreements: bool}
     */
    public function of(Company $company): array
    {
        $agreements = $this->rules->everything();

        return [
            // `register` jsou údaje potvrzené z registru (ARES), `manual` je řekl řemeslník sám, `null` zatím žádné.
            'company_details' => $company->details_source?->value,
            'ico' => $company->ico !== null,
            'price_list_items' => PriceListItem::confirmed()->count(),
            'people' => Person::query()->count(),
            'registry_entry' => $company->registry_entry !== null,
            'bank_accounts' => BankAccount::live()->count(),
            'default_bank_account' => BankAccount::defaultAccount() !== null,
            'price_list_vat_mismatch' => PriceListItem::confirmedVatMismatch($company->vat_payer)->count(),
            'price_basis' => $company->vat_payer ? $company->price_basis : null,
            'assistant_pair' => $company->getAttribute('assistant_voice') !== null,
            'working_hours' => CalendarSettings::query()->exists(),
            'free_agreements' => count(array_filter($agreements, fn (RuleInEffect $rule) => $rule->isOf(FreeKind::NAME, CompanyScopeType::NAME))),
            'template_agreements' => array_any($agreements, fn (RuleInEffect $rule) => $rule->origin === RuleOrigin::Template),
        ];
    }
}
