<?php

namespace App\Domain\Rules\Authorization;

use App\Domain\Actions\Rejection;
use App\Domain\Actions\Targets\Effect;
use App\Domain\Actions\Targets\EntityRef;
use App\Domain\Rules\Actions\AgreeRule;
use App\Domain\Rules\Kinds\MessageAreas;
use App\Domain\Rules\RuleInEffect;
use App\Domain\Rules\RulesInEffect;
use App\Domain\Rules\RuleTarget;
use App\Domain\Rules\RuleTargets;

/**
 * Kříží se dohoda, kterou řemeslník teprve potvrzuje, s některou platnou (#2470; zakladatel 29. 12. 2026: „Jednat, nebo se
 * ptát (Recommended)“)? Vlastní pravidlo nemá: zeptá se {@see Authorization}, jak by po zápisu rozhodla o úkonech Báry
 * v každé oblasti a u každého, koho se nová dohoda týká a platí pro něj některá dohoda. O druzích dohod ani typech
 * rozsahů neví nic. Střet ohlásí, jen když:
 *
 * - nová dohoda a ta druhá říkají opak a žádná není přesnější ({@see Precision::crosses()});
 * - druhou řemeslník řekl; výchozí dohodu firmy ({@see RuleInEffect::isSpoken()}) ne;
 * - „jednej sama“ v tomhle jednom střetu by úkon opravdu pustilo. Jinak by se Bára ptala dál, ať řemeslník řekne cokoli.
 *
 * Dohody i rozsahy čte jednou, ať je úkonů kolikkoli. Ve firmě z `CompanyContext::run()` volajícího (RLS).
 */
final readonly class Crossings
{
    public function __construct(private RulesInEffect $rules, private RuleTargets $targets, private MessageAreas $areas, private Authorization $authorization, private Precision $precision) {}

    /**
     * Platná dohoda, se kterou se nová `$agreement` kříží: první od jejího vlastního rozsahu ke konkrétnějším; `null`, když
     * žádná.
     *
     * @throws Rejection dohodu by nešlo zapsat
     */
    public function of(AgreeRule $agreement): ?RuleInEffect
    {
        $then = $this->rules->assuming($agreement);
        $new = $then->assumed();
        if ($new === null) {
            return null;
        }
        $rules = $then->ranked();
        foreach ($this->concerned($new, $rules) as $target) {
            foreach ($this->acts($target) as $act) {
                $crossed = $this->crossed($new, $act, $target, $rules);
                if ($crossed !== null) {
                    return $crossed;
                }
            }
        }

        return null;
    }

    /**
     * Cíle, u kterých se nová dohoda může s jinou potkat: její rozsah a rozsahy dohod, které leží v něm.
     *
     * @param  list<RuleInEffect>  $rules
     * @return list<RuleTarget>
     */
    private function concerned(RuleInEffect $new, array $rules): array
    {
        $entities = [];
        foreach ([$new, ...$rules] as $rule) {
            $entities["{$rule->scopeType}:{$rule->scopeId}"] ??= new EntityRef((string) $rule->scopeType, (string) $rule->scopeId);
        }

        return array_values(array_filter($this->targets->ofAll(array_values($entities)), fn (RuleTarget $target): bool => $target->covers((string) $new->scopeType, (string) $new->scopeId)));
    }

    /**
     * Co Bára sama v každé oblasti dělá: zpráva o ní i úkon, který nic neposílá, a nakonec zpráva vlastními slovy, u které
     * oblast jako téma určí jen model.
     *
     * @return iterable<Act>
     */
    private function acts(RuleTarget $target): iterable
    {
        foreach ($this->areas->names() as $area) {
            foreach (Effect::cases() as $effect) {
                yield new Act($effect, Initiator::Assistant, $area, $effect === Effect::Outward ? [new Topic($area, trusted: true)] : [], [$target->target], $this->areas->autonomySigned($area));
            }
        }
        $own = $this->areas->ownTexts();
        foreach ($own === null ? [] : $this->areas->names() as $topic) {
            yield new Act(Effect::Outward, Initiator::Assistant, $own, [new Topic($topic, trusted: false)], [$target->target], $this->areas->autonomySigned((string) $own));
        }
    }

    /**
     * Dohoda, kvůli jejímuž střetu s novou by se Bára u úkonu `$act` ptala a po „jednej sama“ už ne.
     *
     * @param  list<RuleInEffect>  $rules
     */
    private function crossed(RuleInEffect $new, Act $act, RuleTarget $target, array $rules): ?RuleInEffect
    {
        $decision = $this->authorization->over($act, $target, $rules);
        $own = $decision->allowed() ? null : array_find($decision->reasons, fn (Reason $reason): bool => $reason->rule->versionId === $new->versionId);

        return $own === null ? null : array_find($decision->reasons, fn (Reason $other): bool => $other->rule->isSpoken() && $this->precision->crosses($own, $other)
            && $this->authorization->over($act, $target, array_map(fn (RuleInEffect $rule): RuleInEffect => $rule->versionId === $new->versionId ? $rule->settling($other->rule) : $rule, $rules))->allowed())?->rule;
    }
}
