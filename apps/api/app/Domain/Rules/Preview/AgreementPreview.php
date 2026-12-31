<?php

namespace App\Domain\Rules\Preview;

use App\Domain\Actions\Rejection;
use App\Domain\Rules\Actions\AgreeRule;
use App\Domain\Rules\Authorization\Authorization;
use App\Domain\Rules\RulesInEffect;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * Co by platilo, kdyby řemeslník potvrdil dohody `$agreements` (ADR 0051, #2538): výsledný stav dohod a u každé z nich
 * co karta řekne. Vlastní pravidla nemá: stav skládá {@see RulesInEffect::assuming()} a ptá se nad ním ten, kdo rozhoduje
 * i jinak ({@see Authorization}, `Crossings`). Karty, které teprve čekají, do stavu nepatří: řemeslník je může zamítnout.
 */
final readonly class AgreementPreview
{
    /**
     * @param  RulesInEffect  $then  dohody, jak by platily po zápisu
     * @param  non-empty-list<PreviewedAgreement>  $agreements  v pořadí vstupu
     */
    private function __construct(public RulesInEffect $then, public array $agreements) {}

    /**
     * Ve firmě z kontextu; nic se nezapíše.
     *
     * @param  non-empty-list<AgreeRule>  $agreements
     *
     * @throws Rejection dohodu by nešlo zapsat
     * @throws ModelNotFoundException člověk nebo zakázka rozsahu z jiné firmy
     */
    public static function of(array $agreements): self
    {
        $rules = app(RulesInEffect::class);
        $company = CompanyContext::active();

        return new self($rules->assuming(...$agreements), array_map(fn (AgreeRule $rule): PreviewedAgreement => PreviewedAgreement::of($rule, $rules, $company), $agreements));
    }
}
