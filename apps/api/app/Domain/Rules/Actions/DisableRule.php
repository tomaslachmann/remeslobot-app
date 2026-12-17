<?php

namespace App\Domain\Rules\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\ActorKind;
use App\Domain\Actions\AggregateLookup;
use App\Domain\Actions\Ceiling\ConcernsCustomer;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\Free\Free;
use App\Domain\Rules\Internal\RuleRecords;
use App\Domain\Rules\Kinds\RuleKinds;
use App\Domain\Rules\Kinds\SelfDisables;
use App\Domain\Rules\RuleState;
use App\Domain\Rules\RuleVersion;

/**
 * Samovypnutí dohody (#1219, ADR 0044): dohoda, jejíž kroky řemeslník třikrát za sebou zahodil, se sama vypne. Stejné
 * ukončení jako {@see EndRule}, jen stav je `disabled_auto` a jedná systém, ne řemeslník. ADR doslova: platí „jen pro
 * volné věty“ (zakladatel 4. 11. 2026: „Jen volné věty (Doporučeno)“). Který druh to je, říká druh sám
 * ({@see SelfDisables}); ostatní (vynucené druhy i tón) odmítne {@see self::NOT_SELF_DISABLING}. Znovu zapnout znamená
 * novou dohodu. Nic se nemaže.
 *
 * Vstup je ID verze, podle které kroky vznikly: mezitím změněná dohoda je `rule_version_not_current`, zahozené kroky
 * staré verze ji nevypnou.
 */
final readonly class DisableRule implements Action, ConcernsCustomer, Free
{
    /** Druh dohody se sám nevypíná. */
    public const string NOT_SELF_DISABLING = 'rule_not_self_disabling';

    public function __construct(public string $ruleVersionId) {}

    /** Týká se téhož zákazníka jako ukončení řemeslníkem ({@see EndRule::customerId()}). */
    public function customerId(): ?string
    {
        return (new EndRule($this->ruleVersionId))->customerId();
    }

    /**
     * @return array{rule_id: string, rule_version_id: string, version: int}
     *
     * @throws Rejection `system_only`, {@see self::NOT_SELF_DISABLING}, `rule_already_ended`, `rule_version_not_current`
     */
    public function handle(ActionContext $context): array
    {
        if ($context->actor->kind !== ActorKind::System) {
            throw new Rejection('system_only', 'Dohoda se sama vypíná jen ze systému.');
        }
        $version = AggregateLookup::find(RuleVersion::class, $this->ruleVersionId);
        if (! app(RuleKinds::class)->get($version->kind) instanceof SelfDisables) {
            throw new Rejection(self::NOT_SELF_DISABLING, 'Dohoda tohohle druhu se sama nevypíná.');
        }

        return RuleRecords::terminate($context, $this->ruleVersionId, RuleState::DisabledAuto);
    }
}
