<?php

namespace App\Domain\BusinessRegister;

/**
 * Ekonomický subjekt, jak ho vede registr: to, co řemeslník potvrzuje ťuknutím.
 *
 * `vatPayer` je aktivní registrace v registru plátců DPH nebo ve skupině DPH; samotné DIČ
 * plátcovství neznamená. U člena skupiny DPH je `dic` DIČ skupiny. Zaniklý subjekt má `ceasedOn`.
 * Data jsou ve tvaru `Y-m-d`.
 *
 * Zápis v rejstříku (§ 435 OZ, #1473): `fileNumber` je spisová značka ve veřejném rejstříku, jak ji registr dává
 * („C 123456/MSPH“); `inTradeRegisterOnly` znamená aktivní zápis v živnostenském rejstříku bez aktivního zápisu
 * ve veřejném rejstříku.
 */
final readonly class RegisteredBusiness
{
    /** @param list<EconomicActivity>|null $economicActivities */
    public function __construct(
        public Ico $ico,
        public string $name,
        public ?string $dic,
        public bool $vatPayer,
        public ?BusinessAddress $address,
        public ?LegalForm $legalForm,
        public ?string $establishedOn,
        public ?string $ceasedOn,
        public ?string $legalFormName = null,
        public ?array $economicActivities = null,
        public ?string $fileNumber = null,
        public bool $inTradeRegisterOnly = false,
    ) {}
}
