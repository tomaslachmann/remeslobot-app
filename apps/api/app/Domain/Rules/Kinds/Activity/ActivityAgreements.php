<?php

namespace App\Domain\Rules\Kinds\Activity;

use App\Domain\Actions\Risk\ActionAreas;
use App\Domain\Rules\Activities\Activities;
use App\Domain\Rules\Activities\OptionalActivities;
use App\Domain\Rules\Activities\OptionalActivity;
use App\Domain\Rules\RuleInEffect;
use App\Domain\Rules\RulesInEffect;
use App\Domain\Rules\RuleTargets;

/** Dohody o činnostech ({@see ActivityKind}) pro ostatní domény. */
final readonly class ActivityAgreements implements Activities
{
    public function __construct(private RulesInEffect $rules, private RuleTargets $targets, private OptionalActivities $activities, private ActionAreas $areas) {}

    public function enabled(string $name): bool
    {
        return array_any(
            $this->rules->layered(ActivityKind::NAME, $this->targets->company()),
            fn (RuleInEffect $rule): bool => ActivityKind::activityOf($rule->params) === $name && ActivityKind::enables($rule->params),
        );
    }

    public function forModel(): array
    {
        $off = $this->off();

        return $off === [] ? [] : ['never_on_your_own' => $off];
    }

    public function off(?string $area = null): array
    {
        $off = array_filter($this->activities->all(), fn (OptionalActivity $activity): bool => ($area === null || $this->areas->of($activity->action())?->name() === $area) && ! $this->enabled($activity->name()));

        return array_values(array_map(fn (OptionalActivity $activity): string => $activity->sentence(false), $off));
    }
}
