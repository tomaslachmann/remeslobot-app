<?php

namespace App\Domain\Proposals\Commands\DetailsCard;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Result;
use App\Domain\BusinessRegister\BusinessAddress;
use App\Domain\Company\Actions\ConfirmCompanyDetails;
use App\Domain\Company\Actions\ConfirmSignedCompanyDetails;
use App\Domain\Company\Company;
use App\Domain\Company\Details\CompanyDetails;
use App\Domain\People\Billing\BillingDetails;
use App\Domain\Proposals\Commands\ApprovedCommand;

/**
 * Společné jádro karet údajů firmy (ručně řečené `set_company_details`, z registru `set_company_from_register`):
 * příkazy se liší jen tím, odkud údaje přišly, karta, podpis a zápis jsou tytéž.
 *
 * Karta ukáže každý údaj, který po zápisu bude jinak, jako „staré → nové“. Co se zapíše, určují pravidla údajů firmy
 * ({@see CompanyDetails::registryEntryAfter()}, {@see CompanyDetails::legalFormNameAfter()}). Ekonomické činnosti na kartě
 * nejsou: jsou popis subjektu z registru, ne údaj na dokladu. Podpis chce změna IČO nebo plátcovství DPH (#1498,
 * zakladatel 25. 11. 2026: „Podpis jen DPH a IČO (Doporučeno)“).
 */
final readonly class CompanyDetailsCard
{
    /** Jak se údaj jmenuje na kartě. */
    private const array LABELS = ['name' => 'jméno', 'address' => 'sídlo', 'ico' => 'IČO', 'dic' => 'DIČ'];

    public function __construct(private Actions $actions) {}

    /**
     * „<otázka> Mění se zápis v rejstříku: nic → Fyzická osoba zapsaná v živnostenském rejstříku.“ Co se nemění, na kartě není.
     *
     * @throws Rejection uložené údaje nemají platný tvar
     */
    public static function text(string $question, CompanyDetails $details): string
    {
        // Věta z registru končí tečkou, karta by měla dvě.
        return sprintf('%s Mění se %s.', $question, rtrim(implode('; ', self::changes(Company::current(), $details)), '.'));
    }

    /** @throws Rejection `vat_id_required`, `unchanged` */
    public static function validate(CompanyDetails $details): void
    {
        $details->requireVatId();
        // Karta bez účinku by řemeslníka jen zdržela.
        if (self::changes(Company::current(), $details) === []) {
            throw new Rejection('unchanged', 'Údaje firmy už jsou zapsané přesně takhle, není co měnit.');
        }
    }

    /** Mění údaje IČO nebo plátcovství DPH firmy, jak je teď? */
    public static function requiresSignature(CompanyDetails $details): bool
    {
        return $details->changesIdentityOf(Company::current());
    }

    /**
     * Zápis za řemeslníka, který souhlasil (aktér od exekutoru, se stropem). Podepsaný souhlas jde jen z karty, která podpis chtěla; nepodepsaný se
     * změnou IČO nebo DPH odmítne stráž akce.
     */
    public function execute(Actor $actor, ApprovedCommand $command, CompanyDetails $details, int $version): Result
    {
        $action = $command->signature === null
            ? new ConfirmCompanyDetails($details, $version)
            : ConfirmSignedCompanyDetails::fromApproved($command, $details, $version);

        return $this->actions->run($actor, $action, $command->idempotencyKey, $command->signature);
    }

    /**
     * @return list<string>
     *
     * @throws Rejection uložené údaje nemají platný tvar
     */
    private static function changes(Company $company, CompanyDetails $details): array
    {
        $before = BillingDetails::told($company->name, new BusinessAddress($company->address_street, $company->address_building_number, $company->address_city, $company->address_postal_code, $company->address_country), $company->ico, $company->dic);
        $after = BillingDetails::told($details->name, $details->address, $details->ico?->value, $details->dic);
        $vatPayer = fn (bool $payer) => $payer ? 'plátce' : 'neplátce';
        $registryEntry = $details->registryEntryAfter($company);
        $legalForm = $details->legalFormNameAfter($company);

        return [
            ...DetailsCard::changes($before, $after, self::LABELS),
            ...($company->vat_payer === $details->vatPayer ? [] : [DetailsCard::change('plátcovství DPH', $vatPayer($company->vat_payer), $vatPayer($details->vatPayer))]),
            ...($company->legal_form_name === $legalForm ? [] : [DetailsCard::change('právní forma', $company->legal_form_name, $legalForm)]),
            // Věta o zápisu z registru končí tečkou, proto je na kartě poslední.
            ...($company->registry_entry === $registryEntry ? [] : [DetailsCard::change('zápis v rejstříku', $company->registry_entry, $registryEntry)]),
        ];
    }
}
