<?php

namespace App\Domain\Rules\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\ActorKind;
use App\Domain\Actions\AggregateLookup;
use App\Domain\Actions\Ceiling\ConcernsCustomer;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\AlwaysConfirm\AlwaysConfirm;
use App\Domain\Rules\Internal\RuleRecords;
use App\Domain\Rules\RuleVersion;
use App\Domain\Rules\Scopes\ScopeTypes;

/**
 * Řemeslník ukončí dohodu bez náhrady (#1616; zakladatel 5. 12. 2026: „ber to tak, ze kazda akce je i autoriazce
 * dohoda. tzn muze to uziovatel zakazat“, „vse je dohoda my jen dodame defaulty“). Platná verze dostane konec
 * platnosti, dohoda přejde do `ended` a přestane platit všude, kde se dohody čtou: po ukončení dohody o samostatnosti
 * se parťák zase ptá. Stejně jde ukončit i výchozí dohoda nebo dohoda ze šablony oboru; šablonu další potvrzení
 * znovu nepřidá ({@see AdoptRuleTemplates}). Nic se nemaže, verze zůstávají v historii.
 *
 * Vstup je ID platné verze, tedy i očekávaná verze (jako `supersedes` u {@see AgreeRule}): mezitím nahrazená verze je
 * `rule_version_not_current`, už ukončená dohoda `rule_already_ended`. Ukončuje jen řemeslník; parťák ji jen navrhne
 * (třída rizika „vždy na potvrzení“ jako u potvrzení dohody, zakladatel u #1616: „Vždy s potvrzením“).
 */
final readonly class EndRule implements Action, AlwaysConfirm, ConcernsCustomer
{
    public function __construct(public string $ruleVersionId) {}

    /** Dohoda pro člověka nebo zakázku se týká jejího zákazníka jako u {@see AgreeRule::customerId()}. */
    public function customerId(): ?string
    {
        $version = AggregateLookup::find(RuleVersion::class, $this->ruleVersionId);

        return app(ScopeTypes::class)->find($version->scope_type)?->customerId($version->scope_id);
    }

    /**
     * @return array{rule_id: string, rule_version_id: string, version: int}
     *
     * @throws Rejection `tradesman_only`, `rule_already_ended`, `rule_version_not_current`
     */
    public function handle(ActionContext $context): array
    {
        if ($context->actor->kind !== ActorKind::Tradesman || $context->actor->id === null) {
            throw new Rejection('tradesman_only', 'Dohodu ukončuje jen řemeslník.');
        }

        return RuleRecords::terminate($context, $this->ruleVersionId);
    }
}
