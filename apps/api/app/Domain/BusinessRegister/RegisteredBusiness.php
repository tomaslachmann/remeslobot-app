<?php

namespace App\Domain\BusinessRegister;

/**
 * Ekonomický subjekt, jak ho vede registr: to, co řemeslník potvrzuje ťuknutím.
 *
 * `vatPayer` je aktivní registrace v registru plátců DPH nebo ve skupině DPH; samotné DIČ
 * plátcovství neznamená. U člena skupiny DPH je `dic` DIČ skupiny. Zaniklý subjekt má `ceasedOn`.
 * Data jsou ve tvaru `Y-m-d`.
 */
final readonly class RegisteredBusiness
{
    public function __construct(
        public Ico $ico,
        public string $name,
        public ?string $dic,
        public bool $vatPayer,
        public ?BusinessAddress $address,
        public ?string $legalForm,
        public ?string $establishedOn,
        public ?string $ceasedOn,
    ) {}
}
