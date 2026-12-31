<?php

namespace App\Domain\Assistant\Tools\ProposeRule;

use App\Domain\Actions\Rejection;
use App\Domain\Assistant\Tools\CommandCards\CommandCards;
use App\Domain\Assistant\Tools\SearchRecords\SearchRecordsTool;
use App\Domain\Assistant\Tools\SourcedResult;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Company\Company;
use App\Domain\Drawer\Records\RecordAddress;
use App\Domain\Proposals\Commands\AgreeRule\AgreeRuleCommand;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Rules\Kinds\AgreementRelation;
use App\Domain\Rules\Kinds\ChangesNothing;
use App\Domain\Rules\Kinds\RuleKind;
use App\Domain\Rules\RuleInEffect;
use App\Domain\Rules\RulesInEffect;
use App\Domain\Rules\Scopes\ScopeType;
use App\Domain\Rules\Scopes\ScopeTypes;
use App\Support\Time\IsoTimeRange;
use Illuminate\Support\Arr;

/**
 * Rozsahy návrhu dohody (`propose_rule`): které Bára smí nabídnout, rozsah z jejího vstupu, co na rozsahu už platí
 * a proč rozsah neprošel. Jedno místo pro kartu z věty řemeslníka i pro kartu `learning` (#1214).
 */
final readonly class RuleScopes
{
    /**
     * Návrh, který by nic nezměnil, kartu nezaloží (živé ověření 5. 12. 2026: Bára slibovala, že bude posílat bez
     * potvrzení). TODO(#746): změna textu pro model bez evalu.
     */
    public const string NO_CHANGE = 'Nic se nenavrhlo, protože by se nic nezměnilo: %s. '
        .'Karty ke schválení proto zůstávají jako dosud. '
        .'Řekni mu to na rovinu a netvrď, že od teď budeš něco dělat jinak nebo bez jeho souhlasu.';

    public function __construct(private ScopeTypes $scopes) {}

    /**
     * Proč by dohoda ze vstupu příkazu `$agreement` nic nezměnila ({@see self::NO_CHANGE}), nebo `null`. Návrh, který něco
     * nahrazuje (`supersedes`) nebo ukončí odporující dohodu (`ends`), něco mění vždy (review #1783 S1). Jinak: stejná
     * dohoda už na rozsahu platí (stejné parametry, u druhu bez parametrů stejná věta), nebo to druh pozná sám
     * ({@see ChangesNothing}) z platných dohod a z čekajících kart dohod téhož druhu na subjektu tahu `$subject`
     * (zákaz, který čeká na kartě z téhož tahu, jde výjimkou zrušit, review #1783 B1). Ve firmě z kontextu.
     *
     * @param  array<string, mixed>  $agreement  vstup příkazu `AgreeRuleCommand` po ověření
     *
     * @throws Rejection
     */
    public function noChange(RuleKind $kind, ScopeType $scope, string $scopeId, array $agreement, SubjectRef $subject): ?ToolOutcome
    {
        if (($agreement['ends'] ?? []) !== [] || isset($agreement['supersedes'])) {
            return null;
        }
        /** @var array<string, mixed> $raw ověřené příkazem */
        $raw = is_array($agreement['params'] ?? null) ? $agreement['params'] : [];
        // Uložený tvar: druh parametry normalizuje (samostatnost ukládá oblast z `area` jako `topic`, review #1804 L1).
        $params = $raw === [] ? [] : $kind->params($raw);
        $onScope = app(RulesInEffect::class)->onScope($kind->name(), $scope->name(), $scope->scopeId($scopeId === '' ? null : $scopeId, Company::current()->id));
        $same = array_find($onScope, fn (RuleInEffect $rule) => $rule->params == $params && ($params !== [] || $rule->sentence === ($agreement['sentence'] ?? null)));
        $reason = $same === null ? null : "stejná dohoda už platí: „{$same->sentence}“";
        if ($reason === null && $kind instanceof ChangesNothing) {
            $reason = $kind->unchanged($params, $scope->specificity(), $this->agreements($kind, $subject));
        }

        return $reason === null ? null : new ToolOutcome(sprintf(self::NO_CHANGE, $reason));
    }

    /**
     * Platné dohody druhu `$kind` ve firmě a čekající karty dohod téhož druhu na subjektu `$subject`: parametry a jak
     * konkrétní je jejich rozsah.
     *
     * @return list<array{params: array<array-key, mixed>, specificity: int}>
     */
    private function agreements(RuleKind $kind, SubjectRef $subject): array
    {
        $inEffect = array_map(
            fn (RuleInEffect $rule) => ['params' => $rule->params, 'specificity' => $this->scopes->get((string) $rule->scopeType)->specificity()],
            array_values(array_filter(app(RulesInEffect::class)->everything(), fn (RuleInEffect $rule) => $rule->kind === $kind->name())),
        );
        $pending = CommandCards::pending($subject, AgreeRuleCommand::NAME, ['kind' => [$kind->name()]])->map(fn (Proposal $card) => [
            'params' => (array) data_get($card->payload, 'command.input.params', []),
            'specificity' => $this->scopes->get(Arr::string((array) data_get($card->payload, 'command.input'), 'scope_type'))->specificity(),
        ])->values()->all();

        return [...$inEffect, ...$pending];
    }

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
        return $rejection->reasonCode === AgreeRuleCommand::SCOPE_NOT_FOUND
            ? $this->notFound($scope)
            : ToolOutcome::error(ProposeRuleTool::NOT_PROPOSED.$rejection->getMessage());
    }

    /** Člověk nebo zakázka rozsahu ve firmě není. */
    public function notFound(ScopeType $scope): ToolOutcome
    {
        return ToolOutcome::error(sprintf(ProposeRuleTool::FIND_SCOPE, SearchRecordsTool::NAME, (string) $scope->recordKind()));
    }

    /**
     * Dohody téhož druhu, které na rozsahu návrhu už platí a které nová dohoda s parametry `$params` nahradit musí
     * ({@see AgreementRelation::Replaces}), s ID a začátkem platnosti pro Báru; `null`, když není co ukázat. Odporující
     * dohody ukončí zápis sám a karta je řekne, volbou modelu nejsou (review #1431 kolo 2 S1). Bez `supersedes` výpis,
     * s `none` jen u druhu, který se nesčítá (souběžná verze by je bez řečí vystřídala), s ID dohody nic: nahrazení ověří
     * příkaz. Ve firmě z kontextu, rozsah ověřilo {@see AgreeRuleCommand::validate()}.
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
        $rules = array_values(array_filter(
            app(RulesInEffect::class)->onScope($kind->name(), $scope->name(), $scope->scopeId($scopeId === '' ? null : $scopeId, $company->id)),
            fn (RuleInEffect $rule) => AgreementRelation::between($kind, $params, $rule->params) === AgreementRelation::Replaces,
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
