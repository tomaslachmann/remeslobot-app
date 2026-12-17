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
use App\Domain\Rules\RuleState;
use App\Domain\Rules\RuleVersion;
use App\Domain\Rules\Scopes\ScopeTypes;

/**
 * Samovypnutí dohody (#1219, ADR 0044): dohoda, jejíž kroky řemeslník třikrát za sebou zahodil, se sama vypne. Stejné
 * ukončení jako {@see EndRule}, jen stav je `disabled_auto` a jedná systém, ne řemeslník. Vypnout jde jen dohodu,
 * kterou následuje model; druh vynucený kódem se sám nevypne nikdy (zakladatel 4. 11. 2026: „Jen volné věty
 * (Doporučeno)“), to odmítne {@see self::ENFORCED}. Znovu zapnout znamená novou dohodu. Nic se nemaže.
 *
 * Vstup je ID verze, podle které kroky vznikly: mezitím změněná dohoda je `rule_version_not_current`, zahozené kroky
 * staré verze ji nevypnou.
 */
final readonly class DisableRule implements Action, ConcernsCustomer, Free
{
    /** Druh dohody vynucuje kód, sám se nevypne. */
    public const string ENFORCED = 'rule_enforced';

    public function __construct(public string $ruleVersionId) {}

    /** Dohoda pro člověka nebo zakázku se týká jejího zákazníka jako u {@see EndRule::customerId()}. */
    public function customerId(): ?string
    {
        $version = AggregateLookup::find(RuleVersion::class, $this->ruleVersionId);

        return app(ScopeTypes::class)->find($version->scope_type)?->customerId($version->scope_id);
    }

    /**
     * @return array{rule_id: string, rule_version_id: string, version: int}
     *
     * @throws Rejection `system_only`, {@see self::ENFORCED}, `rule_already_ended`, `rule_version_not_current`
     */
    public function handle(ActionContext $context): array
    {
        if ($context->actor->kind !== ActorKind::System) {
            throw new Rejection('system_only', 'Dohoda se sama vypíná jen ze systému.');
        }
        $version = AggregateLookup::find(RuleVersion::class, $this->ruleVersionId);
        if (app(RuleKinds::class)->get($version->kind)->enforced()) {
            throw new Rejection(self::ENFORCED, 'Dohodu tohohle druhu hlídá kód, sama se nevypne.');
        }

        return RuleRecords::terminate($context, $this->ruleVersionId, RuleState::DisabledAuto);
    }
}
