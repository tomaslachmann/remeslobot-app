<?php

namespace App\Domain\Assistant\Tools\ProposeRule;

use App\Domain\Actions\Rejection;
use App\Domain\Assistant\Tools\SearchRecords\SearchRecordsTool;
use App\Domain\Assistant\Tools\SourcedResult;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Company\Company;
use App\Domain\Drawer\Records\RecordAddress;
use App\Domain\Proposals\Commands\AgreeRule\AgreeRuleCommand;
use App\Domain\Rules\Kinds\AgreementRelation;
use App\Domain\Rules\Kinds\RuleKind;
use App\Domain\Rules\RulesInEffect;
use App\Domain\Rules\Scopes\ScopeType;
use App\Domain\Rules\Scopes\ScopeTypes;
use App\Support\Time\IsoTimeRange;

/**
 * Rozsahy návrhu dohody (`propose_rule`): které Bára smí nabídnout, rozsah z jejího vstupu, co na rozsahu už platí
 * a proč rozsah neprošel. Jedno místo pro kartu z věty řemeslníka i pro kartu `learning` (#1214).
 */
final readonly class RuleScopes
{
    public function __construct(private ScopeTypes $scopes) {}

    /**
     * Rozsahy, které Bára smí navrhnout: jen ty, jejichž členy kód počítá.
     *
     * @return list<ScopeType>
     */
    public function offered(): array
    {
        return array_values(array_filter($this->scopes->all(), fn (ScopeType $scope) => $scope->countsMembers()));
    }

    /**
     * Nabízený rozsah `$name` s ID z adresy, jak ji Bára viděla u řádku (`people/…`); jinak chyba pro Báru.
     *
     * @return array{ScopeType, string}|ToolOutcome
     */
    public function resolve(string $name, string $value): array|ToolOutcome
    {
        $scope = array_find($this->offered(), fn (ScopeType $scope) => $scope->name() === $name);
        if ($scope === null) {
            return ToolOutcome::error(ProposeRuleTool::NOT_PROPOSED.'takový rozsah dohody zatím nenabízíš, vyber ze scope.');
        }
        $value = trim($value);
        $recordKind = $scope->recordKind();
        $scopeId = $recordKind === null || ! str_contains($value, '/') ? $value : RecordAddress::idOf($value, $recordKind);

        return $scopeId === null
            ? ToolOutcome::error(ProposeRuleTool::NOT_PROPOSED."u {$name} pošli ID nebo adresu ".(string) $recordKind.'/… z výsledku jiného nástroje.')
            : [$scope, $scopeId];
    }

    /** Proč dohoda na rozsahu `$scope` neprošla ověřením příkazu; u člověka nebo zakázky mimo firmu i kudy ID najít. */
    public function refusal(Rejection $rejection, ScopeType $scope): ToolOutcome
    {
        return ToolOutcome::error($rejection->reasonCode === AgreeRuleCommand::SCOPE_NOT_FOUND
            ? sprintf(ProposeRuleTool::FIND_SCOPE, SearchRecordsTool::NAME, (string) $scope->recordKind())
            : ProposeRuleTool::NOT_PROPOSED.$rejection->getMessage());
    }

    /**
     * Dohody téhož druhu, které na rozsahu návrhu už platí a s novou s parametry `$params` souvisí
     * ({@see AgreementRelation}), s ID a začátkem platnosti pro Báru; `null`, když není co ukázat. Bez `supersedes` všechny
     * související. S `none` jen ty, které nová u druhu, který se nesčítá, nahradit musí (souběžná verze by je bez řečí
     * vystřídala); s ID dohody nic, nahrazení ověří příkaz. Ve firmě z kontextu, rozsah ověřilo {@see AgreeRuleCommand::validate()}.
     *
     * @param  array<string, mixed>  $params
     *
     * @throws Rejection
     */
    public function sameScope(RuleKind $kind, ScopeType $scope, string $scopeId, array $params, string $supersedes): ?ToolOutcome
    {
        if (! in_array($supersedes, ['', ProposeRuleTool::NO_REPLACEMENT], true) || ($supersedes !== '' && $kind->stacks())) {
            return null;
        }
        $company = Company::current();
        $related = [];
        foreach (app(RulesInEffect::class)->onScope($kind->name(), $scope->name(), $scope->scopeId($scopeId === '' ? null : $scopeId, $company->id)) as $rule) {
            $relation = AgreementRelation::between($kind, $params, $rule->params);
            if ($relation === AgreementRelation::Replaces || ($relation !== null && $supersedes === '')) {
                $related[] = [$rule, $relation];
            }
        }
        if ($related === []) {
            return null;
        }
        $inForce = array_map(fn (array $pair) => [
            'id' => $pair[0]->versionId,
            'sentence' => $pair[0]->sentence,
            'valid_from' => $pair[0]->validFrom === null ? null : IsoTimeRange::instantIn($pair[0]->validFrom, $company->timezone),
        ], $related);
        $single = ! $kind->stacks() && in_array(AgreementRelation::Replaces, array_column($related, 1), true);

        return new ToolOutcome(SourcedResult::of(ProposeRuleTool::NAME, ['in_force' => $inForce])->text."\n\n".($single ? ProposeRuleTool::SAME_SCOPE_SINGLE : ProposeRuleTool::SAME_SCOPE));
    }
}
