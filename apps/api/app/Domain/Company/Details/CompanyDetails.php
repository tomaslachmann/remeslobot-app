<?php

namespace App\Domain\Company\Details;

use App\Domain\Actions\Rejection;
use App\Domain\BusinessRegister\BusinessAddress;
use App\Domain\BusinessRegister\EconomicActivity;
use App\Domain\BusinessRegister\Ico;
use App\Domain\BusinessRegister\LegalForm;
use App\Domain\BusinessRegister\RegisteredBusiness;
use App\Domain\Company\Company;
use App\Support\Text\Blank;

/**
 * Potvrzené údaje firmy (CONTEXT: Údaje firmy), včetně právní formy a ekonomických činností
 * převzatých z registru. Ručně řečené smí být bez IČO (nová živnost) i bez sídla.
 *
 * Údaj o zápisu v rejstříku (§ 435 OZ, #1473) je hotová věta k tisku u dodavatele: z registru ji složí
 * {@see fromRegister()} pevnou šablonou ze strukturovaných polí, ručně řečená se uloží, jak ji řemeslník napsal.
 */
final readonly class CompanyDetails
{
    /** Nejdelší údaj o zápisu v rejstříku ve znacích; drží ho i CHECK `companies_registry_entry_length_check`. */
    public const int REGISTRY_ENTRY_MAX = 200;

    /** @param list<EconomicActivity>|null $economicActivities */
    private function __construct(
        public string $name,
        public ?Ico $ico,
        public ?string $dic,
        public bool $vatPayer,
        public ?BusinessAddress $address,
        public DetailsSource $source,
        public ?string $legalFormName = null,
        public ?LegalForm $legalForm = null,
        public ?array $economicActivities = null,
        public ?string $registryEntry = null,
    ) {}

    /**
     * Věta o zápisu v rejstříku ze strukturovaných polí registru; bez zápisu null. Spisová značka se bere, jak ji
     * registr dává, bez číselníku soudů; úřad u živnostenského rejstříku se nedohledává.
     * TODO(#487): znění vět a to, zda je u OSVČ nutný živnostenský úřad, potvrdí účetní. Dva okraje znění: zdroj `vr`
     * zahrnuje i spolkový, nadační, SVJ a další veřejné rejstříky, věta přitom říká „obchodním rejstříku“; věta
     * „Fyzická osoba…“ padne i na nefyzickou osobu zapsanou jen v živnostenském rejstříku.
     */
    private static function registryEntryOf(RegisteredBusiness $business): ?string
    {
        return match (true) {
            $business->fileNumber !== null => "Zapsáno v obchodním rejstříku, spisová značka {$business->fileNumber}.",
            $business->inTradeRegisterOnly => 'Fyzická osoba zapsaná v živnostenském rejstříku.',
            default => null,
        };
    }

    /**
     * Plátce DPH má vždy DIČ, i když údaje přišly z registru (rozhodnutí zakladatele v #74).
     *
     * @throws Rejection `vat_id_required`
     */
    public function requireVatId(): void
    {
        if ($this->vatPayer && $this->dic === null) {
            throw new Rejection('vat_id_required', 'Plátce DPH potřebuje DIČ. Údaje jde zadat ručně.');
        }
    }

    /**
     * Mění tyto údaje IČO (i nic → IČO) nebo plátcovství DPH firmy? Taková změna chce podpis zařízení (#1498, zakladatel
     * 25. 11. 2026: „Podpis jen DPH a IČO (Doporučeno)“); jméno, sídlo, DIČ ani údaj o zápisu ne.
     */
    public function changesIdentityOf(Company $company): bool
    {
        return $this->ico?->value !== $company->ico || $this->vatPayer !== $company->vat_payer;
    }

    /**
     * Zůstane po zápisu vlastní text údaje o zápisu, který řemeslník řekl sám? Potvrzení z registru ho nepřepíše (#1473).
     */
    public function keepsToldRegistryEntryOf(Company $company): bool
    {
        return $this->source === DetailsSource::Register && $company->registry_entry_source === DetailsSource::Manual && $company->registry_entry !== null;
    }

    /** Údaj o zápisu, který firma po zápisu těchto údajů bude mít ({@see keepsToldRegistryEntryOf()}). */
    public function registryEntryAfter(Company $company): ?string
    {
        return $this->keepsToldRegistryEntryOf($company) ? $company->registry_entry : $this->registryEntry;
    }

    /**
     * Ručně řečené údaje se stejným IČO (oprava sídla, údaj o zápisu z rozhovoru) ponechají popis subjektu z registru,
     * právní formu a činnosti (#1474); jiné IČO, údaje bez IČO i údaje z registru ho nahradí.
     */
    public function keepsSubjectOf(Company $company): bool
    {
        return $this->source === DetailsSource::Manual && $this->ico !== null && $this->ico->value === $company->ico;
    }

    /** Název právní formy, který firma po zápisu těchto údajů bude mít ({@see keepsSubjectOf()}). */
    public function legalFormNameAfter(Company $company): ?string
    {
        return $this->keepsSubjectOf($company) ? $company->legal_form_name : $this->legalFormName;
    }

    /** Subjekt z registru, jak ho řemeslník vybral. */
    public static function fromRegister(RegisteredBusiness $business): self
    {
        return new self(
            name: $business->name,
            ico: $business->ico,
            dic: $business->dic,
            vatPayer: $business->vatPayer,
            address: $business->address,
            source: DetailsSource::Register,
            legalFormName: $business->legalFormName,
            legalForm: $business->legalForm,
            economicActivities: $business->economicActivities,
            registryEntry: self::registryEntryOf($business),
        );
    }

    /**
     * Údaje, které řemeslník řekl sám; IČO jen ověřené ({@see Ico::parse()}), registr se neptá. Údaj o zápisu
     * v rejstříku je jeho text na jednom řádku (konce řádků jsou mezery, doklad ho tiskne jako jednu větu) bez
     * okrajových mezer; prázdný je null. Jinak se text nečte ani neopravuje.
     * Nová živnost, kterou registr zatím nevede, se podle IČO později dohledá znovu a nabídne převzetí kartou (#209).
     */
    public static function told(string $name, ?Ico $ico, ?string $dic, bool $vatPayer, ?BusinessAddress $address, ?string $registryEntry = null): self
    {
        return new self($name, $ico, $dic, $vatPayer, $address, DetailsSource::Manual, registryEntry: Blank::trimToNull($registryEntry === null ? null : (string) preg_replace('/\R/u', ' ', $registryEntry)));
    }
}
