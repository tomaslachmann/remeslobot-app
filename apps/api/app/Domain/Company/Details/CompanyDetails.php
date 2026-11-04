<?php

namespace App\Domain\Company\Details;

use App\Domain\BusinessRegister\BusinessAddress;
use App\Domain\BusinessRegister\EconomicActivity;
use App\Domain\BusinessRegister\Ico;
use App\Domain\BusinessRegister\LegalForm;
use App\Domain\BusinessRegister\RegisteredBusiness;

/**
 * Potvrzené údaje firmy (CONTEXT: Údaje firmy), včetně právní formy a ekonomických činností
 * převzatých z registru. Ručně řečené smí být bez IČO (nová živnost) i bez sídla.
 */
final readonly class CompanyDetails
{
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
    ) {}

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
        );
    }

    /**
     * Údaje, které řemeslník řekl sám; IČO jen ověřené ({@see Ico::parse()}), registr se neptá.
     * TODO(#209): nová živnost, kterou ARES zatím nevede, se později dohledá v registru znovu.
     */
    public static function told(string $name, ?Ico $ico, ?string $dic, bool $vatPayer, ?BusinessAddress $address): self
    {
        return new self($name, $ico, $dic, $vatPayer, $address, DetailsSource::Manual);
    }
}
