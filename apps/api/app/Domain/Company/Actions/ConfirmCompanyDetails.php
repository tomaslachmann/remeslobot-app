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
 *
 * Údaj o zápisu v rejstříku (#1473) má vlastní původ (`registry_entry_source`): text, který řemeslník napsal sám,
 * má přednost a potvrzení z registru ho nepřepíše. Ručně řečené údaje ho nahradí jako všechno ostatní.
 *
 * Právní forma a ekonomické činnosti jsou popis subjektu z registru (#1474): ručně řečené údaje se stejným IČO
 * (oprava sídla, doplněný údaj o zápisu z rozhovoru) je ponechají, jiné IČO nebo údaje bez IČO je smažou.
 *
 * Změnu IČO nebo plátcovství DPH (i nic → IČO) pustí jen s podpisem zařízení, který `Actions::run` ověřil
 * ({@see ConfirmSignedCompanyDetails}, zakladatel 25. 11. 2026: „Podpis jen DPH a IČO (Doporučeno)“), jinak odmítne
 * `signature_required`. Platí pro kartu i parťáka mimo kartu. Výjimkou jsou zatím trasy API řemeslníka
 * ({@see self::fromApi()}, TODO(#1498)).
 */
final readonly class ConfirmCompanyDetails implements ConcernsNoCustomer, ConfirmUntilGranted, CustomerNever, ExpectsVersion
{
    /**
     * `$unsignedApi` nastavuje jen {@see self::fromApi()}: výjimka ze stráže podpisu je vidět na místě, kde vzniká,
     * ne podle tvaru aktéra (review #1803 L1). Je ve vstupu, takže ji zapíše i log volání.
     */
    public function __construct(public CompanyDetails $details, public int $expectedVersion, public bool $unsignedApi = false) {}

    /**
     * Zápis z tras API řemeslníka (`PUT /companies/{company}/details` a `…/from-register`), které zatím mění IČO
     * a plátcovství DPH bez podpisu. TODO(#1498): trasy podpis zatím neumí; seznámení přes ně dnes bere firmu z registru.
     */
    public static function fromApi(CompanyDetails $details, int $expectedVersion): self
    {
        return new self($details, $expectedVersion, true);
    }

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
        $this->details->requireVatId();
        $company = LockedAggregate::find(Company::class, $context->companyId());
        AggregateVersion::expect($company, $this->expectedVersion);
        $this->requireSignatureForIdentity($context, $company);
        AggregateVersion::advance($company, $this->expectedVersion);
        $address = $this->details->address;
        $keepsTold = $this->details->source === DetailsSource::Register && $company->registry_entry_source === DetailsSource::Manual && $company->registry_entry !== null;
        $registryEntry = $keepsTold ? $company->registry_entry : $this->details->registryEntry;
        $sameSubject = $this->details->source === DetailsSource::Manual && $this->details->ico !== null && $this->details->ico->value === $company->ico;
        $company->update([
            'name' => $this->details->name,
            'ico' => $this->details->ico?->value,
            'dic' => $this->details->dic,
            'vat_payer' => $this->details->vatPayer,
            'legal_form' => $sameSubject ? $company->legal_form : $this->details->legalForm?->value,
            'legal_form_name' => $sameSubject ? $company->legal_form_name : $this->details->legalFormName,
            'economic_activities' => $sameSubject ? $company->economic_activities : $this->details->economicActivities,
            'address_street' => $address?->street,
            'address_building_number' => $address?->buildingNumber,
            'address_city' => $address?->city,
            'address_postal_code' => $address?->postalCode,
            'address_country' => $address?->country,
            'registry_entry' => $registryEntry,
            'registry_entry_source' => $keepsTold ? DetailsSource::Manual : ($registryEntry === null ? null : $this->details->source),
            'details_source' => $this->details->source,
            'details_confirmed_at' => now(),
        ]);
        $context->record(CompanyDetailsConfirmed::class, $company->id, [
            'version' => $company->version,
            'source' => $this->details->source->value,
        ]);

        return ['version' => $company->version];
    }

    /**
     * IČO a plátcovství DPH mění jen podepsaný souhlas (#1498). Ověřený podpis je v kontextu jen u akce
     * s `RequiresSignature`, takže tuhle stráž nejde obejít vstupem.
     *
     * @throws Rejection `signature_required`
     */
    private function requireSignatureForIdentity(ActionContext $context, Company $company): void
    {
        if ($this->details->changesIdentityOf($company) && $context->signature === null && ! $this->unsignedApi) {
            throw new Rejection('signature_required', 'IČO a plátcovství DPH se mění jen s podpisem řemeslníka na kartě.');
        }
    }
}
