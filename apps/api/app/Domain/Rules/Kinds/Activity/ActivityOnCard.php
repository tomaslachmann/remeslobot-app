<?php

namespace App\Domain\Rules\Kinds\Activity;

use App\Domain\Actions\Risk\ActionAreas;
use App\Domain\Company\Persona\TradesmanAddress;
use App\Domain\Rules\Activities\OptionalActivities;
use App\Domain\Rules\Activities\SpokenActivity;
use App\Domain\Rules\Authorization\Act;
use App\Domain\Rules\Authorization\Authorization;
use App\Domain\Rules\Authorization\Decision;
use App\Domain\Rules\Authorization\Inform;
use App\Domain\Rules\RulesInEffect;
use Closure;

/**
 * Činnost, kterou karta s víc dohodami zapíná: dohody její oblasti pak na kartě mluví jejími slovy. Slíbí jen to, co by
 * po potvrzení opravdu rozhodla {@see Authorization}; jinak platí kanonická věta.
 *
 * @phpstan-type Card list<array{kind: string, params: array<string, mixed>}>
 */
final readonly class ActivityOnCard
{
    public function __construct(private OptionalActivities $activities, private ActionAreas $areas) {}

    /** @param  Card  $card */
    public function actsAlone(?string $area, array $card, RulesInEffect $then, TradesmanAddress $address): ?string
    {
        $activity = $this->of($area, $card);

        return $activity !== null && $this->all($activity, $then, fn (Decision $decision): bool => $decision->allowed()) ? $activity->actsAlone($address) : null;
    }

    /** @param  Card  $card */
    public function staysSilent(?string $area, array $card, RulesInEffect $then, TradesmanAddress $address): ?string
    {
        $activity = $this->of($area, $card);

        return $activity !== null && $this->all($activity, $then, fn (Decision $decision): bool => $decision->allowed() && $decision->inform === Inform::Log) ? $activity->staysSilent($address) : null;
    }

    /** @param  Closure(Decision): bool  $says */
    private function all(SpokenActivity $activity, RulesInEffect $then, Closure $says): bool
    {
        // Registr druhů, do kterého druhy s touhle třídou patří, vede k `Authorization`: až tady.
        $authorization = app(Authorization::class, ['rules' => $then]);

        return array_all($activity->acts(), fn (Act $act): bool => $says($authorization->decide($act)));
    }

    /**
     * Činnost oblasti `$area`, kterou má karta `$card` zapnout; jinak `null`.
     *
     * @param  Card  $card
     */
    private function of(?string $area, array $card): ?SpokenActivity
    {
        foreach ($area === null ? [] : $card as ['kind' => $kind, 'params' => $params]) {
            $activity = $kind === ActivityKind::NAME && ActivityKind::enables($params) ? $this->activities->find((string) ActivityKind::activityOf($params)) : null;
            if ($activity instanceof SpokenActivity && $this->areas->of($activity->action())?->name() === $area) {
                return $activity;
            }
        }

        return null;
    }
}
