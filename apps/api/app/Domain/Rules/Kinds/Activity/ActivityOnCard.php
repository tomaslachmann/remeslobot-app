<?php

namespace App\Domain\Rules\Kinds\Activity;

use App\Domain\Actions\Risk\ActionAreas;
use App\Domain\Rules\Activities\OptionalActivities;
use App\Domain\Rules\Activities\OptionalActivity;

/** Činnost, kterou karta s víc dohodami zapíná: dohody její oblasti pak na kartě mluví jejími slovy. */
final readonly class ActivityOnCard
{
    public function __construct(private OptionalActivities $activities, private ActionAreas $areas) {}

    /**
     * Činnost oblasti `$area`, kterou má karta `$card` zapnout; jinak `null`.
     *
     * @param  list<array{kind: string, params: array<string, mixed>}>  $card
     */
    public function of(?string $area, array $card): ?OptionalActivity
    {
        foreach ($area === null ? [] : $card as ['kind' => $kind, 'params' => $params]) {
            $activity = $kind === ActivityKind::NAME && ActivityKind::enables($params) ? $this->activities->find((string) ActivityKind::activityOf($params)) : null;
            if ($activity !== null && $this->areas->of($activity->action())?->name() === $area) {
                return $activity;
            }
        }

        return null;
    }
}
