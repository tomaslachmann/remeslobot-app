<?php

namespace App\Domain\Rules\Kinds\Activity;

use App\Domain\Actions\Risk\ActionAreas;
use App\Domain\Rules\Activities\Activities;
use App\Domain\Rules\Activities\OptionalActivities;
use App\Domain\Rules\Activities\OptionalActivity;
use App\Domain\Rules\RulesInEffect;
use App\Domain\Rules\RuleTargets;

/** Dohody o činnostech ({@see ActivityKind}) pro ostatní domény. */
final readonly class ActivityAgreements implements Activities
{
    public function __construct(private RulesInEffect $rules, private RuleTargets $targets, private OptionalActivities $activities, private ActionAreas $areas) {}

    public function enabled(string $name): bool
    {
        return $this->agreed()[$name] ?? false;
    }

    public function forModel(): array
    {
        $off = array_map(fn (OptionalActivity $activity): string => $activity->sentence(false), $this->off($this->agreed()));

        return $off === [] ? [] : ['never_on_your_own' => $off];
    }

    public function staysOff(?string $area = null): array
    {
        $agreed = $this->agreed();
        $off = array_filter($this->off($agreed), fn (OptionalActivity $activity): bool => $area === null || $this->areas->of($activity->action())?->name() === $area);

        return array_values(array_map(fn (OptionalActivity $activity): string => $activity->staysOff(isset($agreed[$activity->name()])), $off));
    }

    /**
     * @param  array<string, bool>  $agreed
     * @return list<OptionalActivity> činnosti, které dohoda nezapíná: vypnuté i bez dohody
     */
    private function off(array $agreed): array
    {
        return array_values(array_filter($this->activities->all(), fn (OptionalActivity $activity): bool => ! ($agreed[$activity->name()] ?? false)));
    }

    /**
     * Platné dohody o činnostech jedním čtením, ať je činností kolik chce; činnost bez dohody chybí.
     *
     * @return array<string, bool> jméno činnosti → zapíná ji dohoda?
     */
    private function agreed(): array
    {
        $agreed = [];
        foreach ($this->rules->layered(ActivityKind::NAME, $this->targets->company()) as $rule) {
            $agreed[(string) ActivityKind::activityOf($rule->params)] = ActivityKind::enables($rule->params);
        }

        return $agreed;
    }
}
