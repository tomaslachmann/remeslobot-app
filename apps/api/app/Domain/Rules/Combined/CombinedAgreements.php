<?php

namespace App\Domain\Rules\Combined;

use App\Domain\Actions\Rejection;
use App\Domain\Company\Persona\AssistantPersonas;
use App\Domain\Rules\Actions\AgreeRule;
use App\Domain\Rules\Authorization\Crossings;
use App\Domain\Rules\Internal\RuleDraft;
use App\Domain\Rules\Internal\RuleRecords;
use App\Domain\Rules\Kinds\AgreementRelation;
use App\Domain\Rules\Kinds\ChangesNothing;
use App\Domain\Rules\Kinds\NotesOnCard;
use App\Domain\Rules\Kinds\SpokenOnCard;
use App\Domain\Rules\RuleInEffect;
use App\Domain\Rules\RulesInEffect;
use App\Domain\Rules\RuleTargets;
use App\Domain\Rules\RuleVersion;
use App\Domain\Rules\Scopes\ScopeTypes;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * Víc dohod z jedné věty na jedné kartě (#2538; zakladatel 31. 12. 2026: „jedna věta → jedna srozumitelná karta → jedno
 * potvrzení“). Ke každé části zjistí z platných dohod totéž co karta jedné dohody: kterou nahradí, které ukončí, jestli
 * už platí a s kterou se kříží; navíc co části znamenají jedna pro druhou. Výsledek závisí jen na částech a na
 * platných dohodách, takže zápis ho pod zámkem složí znovu a pozná, že se něco změnilo ({@see CombinedCard::basis()}).
 * O druzích dohod neví nic, ptá se jejich modulů. Ve firmě z kontextu.
 */
final readonly class CombinedAgreements
{
    public const int MAX_PARTS = 5;

    public function __construct(private RulesInEffect $rules, private Crossings $crossings, private RuleTargets $targets, private ScopeTypes $scopes, private AssistantPersonas $personas) {}

    /**
     * Nahrazení u druhu, jehož dohoda platí na rozsahu jen jedna, doplní samo. U druhu, jehož dohody platí vedle sebe
     * (volné věty), ho musí říct část (`supersedes`): posoudit to umí jen model.
     *
     * @param  list<AgreeRule>  $parts
     *
     * @throws Rejection
     * @throws ModelNotFoundException člověk nebo zakázka rozsahu z jiné firmy
     */
    public function of(array $parts): CombinedCard
    {
        $drafts = array_map(fn (AgreeRule $part): RuleDraft => RuleDraft::from($part, CompanyContext::active()), $parts);
        self::refuseOverlap($drafts);
        $onScope = array_map(fn (RuleDraft $draft): array => $this->rules->onScope($draft->kind->name(), $draft->scopeType, $draft->scopeId), $drafts);
        $same = array_map(self::same(...), $drafts, $onScope);
        $replaced = array_map(self::replaced(...), $parts, $drafts, $onScope);
        // O dohodě, kterou řeší jiná část, tahle nerozhoduje: „ve všem jednej sama, ale u peněz se ptej“.
        $spares = self::versions([...$same, ...$replaced]);
        $card = array_map(fn (RuleDraft $draft): array => ['kind' => $draft->kind->name(), 'params' => $draft->params], $drafts);

        $built = [];
        foreach ($drafts as $i => $draft) {
            $ended = RuleRecords::contradicted($draft, null, $spares);
            $holding = $ended === [] ? $same[$i] : null;
            $holds = $holding !== null || ($ended === [] && $replaced[$i] === null && $this->changesNothing($i, $drafts));
            $rule = self::completed($parts[$i], $holds ? null : $replaced[$i]?->versionId, array_map(fn (RuleVersion $version): string => $version->id, $ended));
            $crossed = $holds ? null : $this->crossings->of($rule);
            $built[] = new CombinedPart(
                $rule,
                $draft->kind instanceof SpokenOnCard ? $draft->kind->spoken($draft->params, $card, $this->personas->of(CompanyContext::active())->tradesmanAddress) ?? $draft->sentence : $draft->sentence,
                $this->targets->company()->covers($draft->scopeType, $draft->scopeId) ? null : $this->scopes->get($draft->scopeType)->label($draft->scopeId),
                $holds ? null : $replaced[$i]?->sentence,
                array_map(fn (RuleVersion $version): string => $version->canonical_sentence, $ended),
                $holds,
                $holding->versionId ?? $crossed?->versionId,
                $crossed !== null,
            );
        }

        return new CombinedCard($built, $this->notes($built, $drafts));
    }

    /**
     * Dvě části, ze kterých může platit jen jedna, karta nenabídne.
     *
     * @param  list<RuleDraft>  $drafts
     *
     * @throws Rejection `rule_parts_overlap`
     */
    private static function refuseOverlap(array $drafts): void
    {
        foreach ($drafts as $i => $draft) {
            foreach (array_slice($drafts, 0, $i) as $other) {
                if ($draft->kind->name() === $other->kind->name() && $draft->scopeType === $other->scopeType && $draft->scopeId === $other->scopeId
                    && ($draft->kind->stacks() ? $draft->sentence === $other->sentence : AgreementRelation::between($draft->kind, $draft->params, $other->params) === AgreementRelation::Replaces)) {
                    throw new Rejection('rule_parts_overlap', "dohody „{$other->sentence}“ a „{$draft->sentence}“ mluví o tomtéž a obě platit nemůžou; pošli z nich jen jednu.");
                }
            }
        }
    }

    /** @param  list<RuleInEffect>  $onScope */
    private static function same(RuleDraft $draft, array $onScope): ?RuleInEffect
    {
        return array_find($onScope, fn (RuleInEffect $rule): bool => $rule->params == $draft->params && ($draft->params !== [] || $rule->sentence === $draft->sentence));
    }

    /**
     * @param  list<RuleInEffect>  $onScope
     *
     * @throws Rejection `rule_version_not_current`
     */
    private static function replaced(AgreeRule $part, RuleDraft $draft, array $onScope): ?RuleInEffect
    {
        if (! $draft->kind->stacks()) {
            return array_find($onScope, fn (RuleInEffect $rule): bool => AgreementRelation::between($draft->kind, $draft->params, $rule->params) === AgreementRelation::Replaces);
        }

        return $part->supersedes === null ? null : array_find($onScope, fn (RuleInEffect $rule): bool => $rule->versionId === strtolower($part->supersedes))
            ?? throw new Rejection('rule_version_not_current', 'Nahradit jde jen dohodu, která na stejném rozsahu platí a je stejného druhu.');
    }

    /**
     * Nic by nezměnila část `$i` ani vedle ostatních částí karty ({@see ChangesNothing})?
     *
     * @param  list<RuleDraft>  $drafts
     */
    private function changesNothing(int $i, array $drafts): bool
    {
        $kind = $drafts[$i]->kind;
        if (! $kind instanceof ChangesNothing) {
            return false;
        }
        $agreements = [
            ...array_map(fn (RuleInEffect $rule): array => [$rule->kind, $rule->params, (string) $rule->scopeType], $this->rules->everything()),
            ...array_map(fn (RuleDraft $draft): array => [$draft->kind->name(), $draft->params, $draft->scopeType], array_values(array_diff_key($drafts, [$i => true]))),
        ];
        $related = array_values(array_filter($agreements, fn (array $agreement): bool => $agreement[0] === $kind->name()));

        return $kind->unchanged($drafts[$i]->params, $this->scopes->get($drafts[$i]->scopeType)->specificity(),
            array_map(fn (array $agreement): array => ['params' => $agreement[1], 'specificity' => $this->scopes->get($agreement[2])->specificity()], $related)) !== null;
    }

    /** @param  list<string>  $ends */
    private static function completed(AgreeRule $part, ?string $supersedes, array $ends): AgreeRule
    {
        return new AgreeRule($part->kind, $part->scopeType, $part->scopeId, $part->canonicalSentence, $part->origin, $part->params, $part->originRef, $supersedes, $ends);
    }

    /**
     * Na co karta upozorní ({@see NotesOnCard}) nad dohodami, které budou platit po potvrzení, i když řemeslník některou
     * část odškrtne. Stačí vyzkoušet každou část samotnou a ve dvojici s každou další: upozornění se váže k jedné dohodě
     * a mění ho jiná jedna dohoda. Karta tak podmínku jen vyhodnotí a o dohodách neví nic.
     *
     * @param  list<CombinedPart>  $parts
     * @param  list<RuleDraft>  $drafts
     * @return list<array{text: string, with: list<int>, without: list<int>}>
     *
     * @throws Rejection
     */
    private function notes(array $parts, array $drafts): array
    {
        $optional = array_keys(array_filter($parts, fn (CombinedPart $part): bool => ! $part->holds));
        $notes = [];
        foreach ($drafts as $i => $draft) {
            if (! $draft->kind instanceof NotesOnCard) {
                continue;
            }
            $with = $parts[$i]->holds ? [] : [$i];
            $alone = $draft->kind->cardNote($draft->params, $this->rules->assuming($parts[$i]->rule));
            $without = [];
            foreach (array_values(array_diff($optional, [$i])) as $other) {
                $both = $draft->kind->cardNote($draft->params, $this->rules->assuming($parts[$i]->rule, $parts[$other]->rule));
                if ($both === $alone) {
                    continue;
                }
                $without[] = $other;
                if ($both !== null) {
                    $notes[] = ['text' => $both, 'with' => [...$with, $other], 'without' => []];
                }
            }
            if ($alone !== null) {
                $notes[] = ['text' => $alone, 'with' => $with, 'without' => $without];
            }
        }

        return $notes;
    }

    /**
     * @param  list<RuleInEffect|null>  $rules
     * @return list<string>
     */
    private static function versions(array $rules): array
    {
        return array_values(array_unique(array_filter(array_map(fn (?RuleInEffect $rule): ?string => $rule?->versionId, $rules))));
    }
}
