<?php

namespace App\Domain\Rules\Activities;

use App\Domain\Actions\Risk\ActionAreas;
use App\Domain\Rules\Kinds\Activity\ActivityKind;
use App\Domain\Rules\RuleInEffect;
use App\Domain\Rules\RulesInEffect;
use App\Domain\Rules\RuleTargets;

/**
 * Které volitelné činnosti má firma zapnuté: jediné místo, kde se dohoda {@see ActivityKind} čte. Ptá se ten, kdo činnost
 * spouští sám od sebe, dřív než cokoli udělá; nástroj, kterým si o ni řekne řemeslník, se neptá. Jestli Bára úkon činnosti
 * smí udělat sama a jestli o něm dá vědět, dál rozhoduje `Authorization`. Čte ve firmě z `CompanyContext::run()` volajícího.
 */
final readonly class Activities
{
    public function __construct(private RulesInEffect $rules, private RuleTargets $targets, private OptionalActivities $activities, private ActionAreas $areas) {}

    /** Je činnost `$name` zapnutá? Bez dohody ne. */
    public function enabled(string $name): bool
    {
        return array_any(
            $this->rules->layered(ActivityKind::NAME, $this->targets->company()),
            fn (RuleInEffect $rule): bool => ActivityKind::activityOf($rule->params) === $name && ActivityKind::enables($rule->params),
        );
    }

    /**
     * Co ví model v tahu řemeslníka i ve složce myšlení, ať vypnutou činnost sama nenabídne: věty o tom, co Bára sama od
     * sebe nedělá; bez vypnuté činnosti nic. TODO(#746): text pro model bez evalu.
     *
     * @return array{never_on_your_own?: list<string>}
     */
    public function forModel(): array
    {
        $off = $this->off();

        return $off === [] ? [] : ['never_on_your_own' => $off];
    }

    /**
     * Věty o vypnutých činnostech; s `$area` jen o těch, jejichž akce patří do téhle oblasti.
     *
     * @return list<string>
     */
    public function off(?string $area = null): array
    {
        $off = array_filter($this->activities->all(), fn (OptionalActivity $activity): bool => ($area === null || $this->areas->of($activity->action())?->name() === $area) && ! $this->enabled($activity->name()));

        return array_values(array_map(fn (OptionalActivity $activity): string => $activity->sentence(false), $off));
    }
}
