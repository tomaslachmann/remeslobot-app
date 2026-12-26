<?php

namespace App\Domain\Company\Persona;

use App\Domain\Company\Company;
use App\Domain\Company\Persona\Pairs\AssistantPair;
use App\Support\Tenancy\CompanyContext;

/**
 * Parťák firmy, jak ho dostává aplikace (#457): jméno a rod z persony, tvary jména, ukázka a hlas u poskytovatele z dvojice
 * (`companies.assistant_voice`). Firma bez vybrané dvojice má výchozí jméno, a proto i tvary výchozí dvojice.
 * Tvary jsou data, nic se neskloňuje (ADR 0041). TODO(#1645): tvary vlastního jména z přejmenování větou.
 */
final readonly class CompanyAssistant
{
    /** @param array{genitive: string, dative: string, accusative: string, instrumental: string, possessive_plural: string} $forms */
    private function __construct(
        public string $name,
        public AssistantGender $gender,
        public array $forms,
        public ?string $sampleUrl,
        public ?string $providerVoice,
    ) {}

    public static function of(string $companyId): self
    {
        return CompanyContext::run($companyId, function () use ($companyId) {
            $persona = app(AssistantPersonas::class)->of($companyId);
            $voice = Company::current()->getAttribute('assistant_voice');
            $pair = AssistantPair::fromKey(is_string($voice) ? $voice : null) ?? AssistantPair::DEFAULT;

            return new self($persona->name, $persona->gender, $pair->forms(), $pair->sampleUrl(), $pair->providerVoice());
        });
    }
}
