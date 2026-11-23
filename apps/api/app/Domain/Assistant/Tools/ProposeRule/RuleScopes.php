<?php

namespace App\Domain\Assistant\Tools\ProposeRule;

use App\Domain\Actions\Rejection;
use App\Domain\Assistant\Tools\SearchRecords\SearchRecordsTool;
use App\Domain\Assistant\Tools\SourcedResult;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Company\Company;
use App\Domain\Drawer\Records\RecordAddress;
use App\Domain\Proposals\Commands\AgreeRule\AgreeRuleCommand;
use App\Domain\Rules\Kinds\RuleKind;
use App\Domain\Rules\RuleInEffect;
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
     * Má Bára nejdřív vidět, co na rozsahu platí? Bez `supersedes` ano; u druhu, který se nesčítá, i s `none`:
     * souběžná verze by starou bez řečí vystřídala.
     */
    public static function listFirst(string $supersedes, RuleKind $kind): bool
    {
        return $supersedes === '' || ($supersedes === ProposeRuleTool::NO_REPLACEMENT && ! $kind->stacks());
    }

    /**
     * Dohody téhož druhu, které na rozsahu návrhu už platí, s ID a začátkem platnosti pro Báru;
     * `null`, když žádná. Jen dohody s tématem návrhu `$topic` (`params.topic`, bez tématu `null`): dohody různých
     * témat na stejném rozsahu platí vedle sebe (zakladatel 22. 11. 2026, #260), nová nahrazuje jen dohodu svého tématu.
     * Ve firmě z kontextu, rozsah ověřilo {@see AgreeRuleCommand::validate()}.
     *
     * @throws Rejection
     */
    public function sameScope(RuleKind $kind, ScopeType $scope, string $scopeId, ?string $topic = null): ?ToolOutcome
    {
        $company = Company::current();
        $rules = array_values(array_filter(
            app(RulesInEffect::class)->onScope($kind->name(), $scope->name(), $scope->scopeId($scopeId === '' ? null : $scopeId, $company->id)),
            fn (RuleInEffect $rule) => ($rule->params['topic'] ?? null) === $topic,
        ));
        if ($rules === []) {
            return null;
        }
        $inForce = array_map(fn (RuleInEffect $rule) => [
            'id' => $rule->versionId,
            'sentence' => $rule->sentence,
            'valid_from' => $rule->validFrom === null ? null : IsoTimeRange::instantIn($rule->validFrom, $company->timezone),
        ], $rules);

        return new ToolOutcome(SourcedResult::of(ProposeRuleTool::NAME, ['in_force' => $inForce])->text."\n\n".($kind->stacks() ? ProposeRuleTool::SAME_SCOPE : ProposeRuleTool::SAME_SCOPE_SINGLE));
    }
}
