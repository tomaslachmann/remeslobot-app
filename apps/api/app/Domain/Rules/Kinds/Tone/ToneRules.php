<?php

namespace App\Domain\Rules\Kinds\Tone;

use App\Domain\Rules\RuleInEffect;
use App\Domain\Rules\RulesInEffect;
use App\Domain\Rules\RuleTarget;
use App\Domain\Rules\Scopes\Person\PersonScopeType;
use Carbon\CarbonInterface;

/**
 * Má člověk vlastní dohodu o tónu ({@see ToneKind}, „Panu Novákovi vykám“), která přebije tón firmy? Jediná definice pro
 * kontext tahu (`ToneBrief`, #408) i znění šablon (`TemplateWordings`, #56). Čte ve firmě z `CompanyContext::run()` volajícího.
 */
final readonly class ToneRules
{
    public function __construct(private RulesInEffect $rules) {}

    /** Dohoda o tónu jen pro člověka `$personId`; `null`, když pro něj platí tón firmy (i bez známého člověka). */
    public function personal(?string $personId, ?CarbonInterface $at = null): ?RuleInEffect
    {
        $tone = $personId === null ? null : $this->rules->of(ToneKind::NAME, new RuleTarget($personId), $at);

        return $tone?->scopeType === PersonScopeType::NAME ? $tone : null;
    }
}
