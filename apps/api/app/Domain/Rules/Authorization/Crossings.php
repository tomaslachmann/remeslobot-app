<?php

namespace App\Domain\Rules\Authorization;

use App\Domain\Actions\Rejection;
use App\Domain\Actions\Targets\Effect;
use App\Domain\Actions\Targets\EntityRef;
use App\Domain\Rules\Actions\AgreeRule;
use App\Domain\Rules\Kinds\MessageAreas;
use App\Domain\Rules\RuleInEffect;
use App\Domain\Rules\RuleOrigin;
use App\Domain\Rules\RulesInEffect;
use App\Domain\Rules\RuleTarget;
use App\Domain\Rules\RuleTargets;

/**
 * Kříží se dohoda, kterou řemeslník teprve potvrzuje, s některou platnou (#2470; zakladatel 29. 12. 2026: „Jednat, nebo se
 * ptát (Recommended)“)? Vlastní pravidlo nemá: zeptá se {@see Authorization}, jak by po zápisu rozhodla o úkonech Báry
 * v každé oblasti a u každého, koho se nová dohoda týká a platí pro něj některá dohoda. O druzích dohod ani typech
 * rozsahů neví nic. Střet ohlásí, jen když:
 *
 * - nová dohoda je jednou z té dvojice a jedna z dvojice úkon povoluje;
 * - druhou řemeslník řekl; výchozí dohodu firmy ({@see RuleOrigin::Default}) ne;
 * - přednost povolení by ho opravdu vyřešila. Jinak by se Bára ptala dál, ať řemeslník řekne cokoli.
 *
 * Dohody i rozsahy čte jednou, ať je úkonů kolikkoli. Ve firmě z `CompanyContext::run()` volajícího (RLS).
 */
final readonly class Crossings
{
    public function __construct(private RulesInEffect $rules, private RuleTargets $targets, private MessageAreas $areas, private Authorization $authorization) {}

    /**
     * První střet nové dohody `$agreement`, od jejího vlastního rozsahu ke konkrétnějším; `null`, když žádný není.
     *
     * @throws Rejection dohodu by nešlo zapsat
     */
    public function of(AgreeRule $agreement): ?Crossing
    {
        $then = $this->rules->assuming($agreement);
        $new = $then->assumed();
        if ($new === null) {
            return null;
        }
        $rules = $then->ranked();
        foreach ($this->concerned($new, $rules) as $target) {
            foreach ($this->acts($target) as $act) {
                foreach ($this->authorization->over($act, $target, $rules)->crossings() as $pair) {
                    $crossing = self::between($new, $pair);
                    if ($crossing !== null && $this->solvable($crossing, $new, $act, $target, $rules)) {
                        return $crossing;
                    }
                }
            }
        }

        return null;
    }

    /** Dohody se od zobrazení karty změnily: řemeslník odpovídal na jiný střet, než jaký by zápis vyřešil. */
    public static function changed(): Rejection
    {
        return new Rejection('rule_crossing_changed', 'Mezitím se dohody změnily, nic se nezapsalo.');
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

    /** @return iterable<Act> co Bára sama v každé oblasti dělá: zpráva o ní i úkon, který nic neposílá */
    private function acts(RuleTarget $target): iterable
    {
        foreach ($this->areas->names() as $area) {
            foreach (Effect::cases() as $effect) {
                yield new Act($effect, Initiator::Assistant, $area, $effect === Effect::Outward ? [new Topic($area, trusted: true)] : [], [$target->target], $this->areas->autonomySigned($area));
            }
        }
    }

    /** @param  array{Reason, Reason}  $pair */
    private static function between(RuleInEffect $new, array $pair): ?Crossing
    {
        [$own, $other] = $pair[0]->rule->versionId === $new->versionId ? $pair : [$pair[1], $pair[0]];
        if ($own->rule->versionId !== $new->versionId || $other->rule->origin === RuleOrigin::Default) {
            return null;
        }

        return match (true) {
            self::allows($own) => new Crossing($other->rule, newAllows: true),
            self::allows($other) => new Crossing($other->rule, newAllows: false),
            default => null,
        };
    }

    private static function allows(Reason $reason): bool
    {
        return $reason->says === Execution::Allow || $reason->lifts;
    }

    /** @param  list<RuleInEffect>  $rules */
    private function solvable(Crossing $crossing, RuleInEffect $new, Act $act, RuleTarget $target, array $rules): bool
    {
        $grant = $crossing->newAllows ? $new : $crossing->with;
        $since = $new->validFrom?->addMicrosecond();

        return $since !== null && $this->authorization->over($act, $target, array_map(
            fn (RuleInEffect $rule): RuleInEffect => $rule->versionId === $grant->versionId ? $rule->prevailing($since) : $rule,
            $rules,
        ))->allowed();
    }
}
