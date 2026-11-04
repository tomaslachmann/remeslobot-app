<?php

namespace App\Domain\Appointments\Limits\AssistantSurveysOnly;

use App\Domain\Actions\Action;
use App\Domain\Actions\Actor;
use App\Domain\Actions\ActorKind;
use App\Domain\Actions\HardLimit;
use App\Domain\Appointments\Actions\HoldAppointment;
use App\Domain\Appointments\Kinds\AppointmentKinds;

/**
 * Pevná hranice (CONTEXT: Druh termínu): zaměření smí parťák zákazníkovi nabídnout a podržet
 * sám, práci jen řemeslník, nebo parťák, který jedná za něj (#212). Který druh smí, říká modul
 * druhu. S povolením oblasti v rozsahu zákazníka zakázky (strop brány, #344) podrží parťák
 * i práci (zakladatel 3. 11. 2026: „Potvrdit i držet čas na práci“).
 */
final readonly class AssistantSurveysOnly implements HardLimit
{
    public function __construct(private AppointmentKinds $kinds) {}

    public function check(Actor $actor, Action $action): ?string
    {
        if ($actor->kind !== ActorKind::Assistant || $actor->actsForUser() || $actor->actsWithGrant() || ! $action instanceof HoldAppointment) {
            return null;
        }

        return $this->kinds->of($action->kind)->assistantMayOffer() ? null : 'Tenhle druh termínu nabízí jen řemeslník.';
    }
}
