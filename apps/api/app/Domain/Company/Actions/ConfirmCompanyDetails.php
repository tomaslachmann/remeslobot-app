<?php

namespace App\Domain\Company\Actions;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\AggregateVersion;
use App\Domain\Actions\Ceiling\ConcernsNoCustomer;
use App\Domain\Actions\ExpectsVersion;
use App\Domain\Actions\LockedAggregate;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\ConfirmUntilGranted\ConfirmUntilGranted;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\BusinessRegister\EconomicActivity;
use App\Domain\BusinessRegister\Ico;
use App\Domain\Company\Company;
use App\Domain\Company\CompanyRoles;
use App\Domain\Company\Details\CompanyDetails;
use App\Domain\Company\Details\DetailsSource;
use App\Domain\Company\Events\CompanyDetailsConfirmed;

/**
 * Uloží údaje firmy, které řemeslník potvrdil (z registru nebo řečené sám), a zapíše, kdy a odkud.
 * Údaje celé nahradí, takže chybějící sídlo nebo DIČ smaže i dřívější hodnotu. Registr akce
 * nevolá: údaje z něj načte volající předem. Volající, který na registr čeká, nesmí mít otevřenou
 * transakci (API to zajišťuje middlewarem `company.without_transaction`, tah parťáka `actingFor`).
 */
final readonly class ConfirmCompanyDetails implements ConcernsNoCustomer, ConfirmUntilGranted, CustomerNever, ExpectsVersion
{
    public function __construct(public CompanyDetails $details, public int $expectedVersion) {}

    /**
     * Část vstupu příkazu, kterou určuje požadavek na údaje z registru: IČO, zdroj a očekávaná
     * verze. Zbytek údajů dodá registr, takže opakování téhož požadavku se pozná i bez něj.
     *
     * @return array<string, mixed>
     */
    public static function fromRegisterInput(Ico $ico, int $expectedVersion): array
    {
        return ['details' => ['ico' => ['value' => $ico->value], 'source' => DetailsSource::Register->value], 'expectedVersion' => $expectedVersion];
    }

    /** @throws Rejection */
    public function handle(ActionContext $context): array
    {
        // Údaje na dokladech smí měnit jen vlastník firmy (stejně jako ostatní nastavení firmy).
        CompanyRoles::requireOwner($context);
        // Plátce DPH má vždy DIČ, i když údaje přišly z registru (rozhodnutí zakladatele v #74).
        if ($this->details->vatPayer && $this->details->dic === null) {
            throw new Rejection('vat_id_required', 'Plátce DPH potřebuje DIČ. Údaje jde zadat ručně.');
        }
        $company = LockedAggregate::find(Company::class, $context->companyId());
        AggregateVersion::expect($company, $this->expectedVersion);
        AggregateVersion::advance($company, $this->expectedVersion);
        $address = $this->details->address;
        $company->update([
            'name' => $this->details->name,
            'ico' => $this->details->ico?->value,
            'dic' => $this->details->dic,
            'vat_payer' => $this->details->vatPayer,
            'legal_form' => $this->details->legalForm,
            'legal_form_name' => $this->details->legalFormName,
            'economic_activities' => $this->details->economicActivities === null ? null : array_map(
                fn (EconomicActivity $activity) => $activity->toArray(), $this->details->economicActivities,
            ),
            'address_street' => $address?->street,
            'address_building_number' => $address?->buildingNumber,
            'address_city' => $address?->city,
            'address_postal_code' => $address?->postalCode,
            'address_country' => $address?->country,
            'details_source' => $this->details->source,
            'details_confirmed_at' => now(),
        ]);
        $context->record(CompanyDetailsConfirmed::class, $company->id, [
            'version' => $company->version,
            'source' => $this->details->source->value,
        ]);

        return ['version' => $company->version];
    }
}
