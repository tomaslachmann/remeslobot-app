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
 * druhu.
 *
 * TODO(#213): v rozhovoru se zákazníkem s povolenou oblastí termínů smí parťák termín potvrdit
 * i podržet práci (zakladatel 3. 11. 2026: „Potvrdit i držet čas na práci“); hranice pak pustí
 * i parťáka s povolením oblasti v rozsahu zákazníka a potvrdí za stranu řemeslníka. Přijde
 * s nástroji zákaznického režimu a povolením (#58).
 */
final readonly class AssistantSurveysOnly implements HardLimit
{
    public function __construct(private AppointmentKinds $kinds) {}

    public function check(Actor $actor, Action $action): ?string
    {
        if ($actor->kind !== ActorKind::Assistant || $actor->actsForUser() || ! $action instanceof HoldAppointment) {
            return null;
        }

        return $this->kinds->of($action->kind)->assistantMayOffer() ? null : 'Tenhle druh termínu nabízí jen řemeslník.';
    }
}
