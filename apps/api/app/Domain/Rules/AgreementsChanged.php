<?php

namespace App\Domain\Rules;

use App\Domain\Actions\Rejection;
use App\Domain\Company\Persona\AssistantPersonas;
use App\Support\Tenancy\CompanyContext;

/** Karta stojí na dohodách, které se od jejího zobrazení změnily: nic se neprovede a řemeslník se na ni má podívat znovu. */
final readonly class AgreementsChanged
{
    /** Schválil zakladatel 30. 12. 2026: „S výzvou (Recommended)“. */
    private const string CHANGED = 'Naše dohody se mezitím změnily, tak jsem tuhle %s. Podívej se na ni prosím znovu.';

    public function __construct(private AssistantPersonas $personas) {}

    /** Tvary slovesa podle rodu parťáka říkají, co neudělal („neuložila“, „neposlal“). Ve firmě z kontextu. */
    public function rejection(string $feminine, string $masculine): Rejection
    {
        return new Rejection('rule_crossing_changed', sprintf(self::CHANGED, $this->personas->of(CompanyContext::active())->gender->pick($feminine, $masculine)));
    }
}
