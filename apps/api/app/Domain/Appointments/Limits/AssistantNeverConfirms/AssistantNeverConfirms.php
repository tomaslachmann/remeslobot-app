<?php

namespace App\Domain\Appointments\Limits\AssistantNeverConfirms;

use App\Domain\Actions\Action;
use App\Domain\Actions\Actor;
use App\Domain\Actions\ActorKind;
use App\Domain\Actions\HardLimit;
use App\Domain\Appointments\Actions\ConfirmAppointment;

/**
 * Pevná hranice (datový model §9.1): parťák, který nejedná za uživatele (rozhovor se
 * zákazníkem), nepřevede termín do domluveného. Potvrzuje řemeslník (sám, nebo parťák za něj,
 * když ho o to požádá nebo má oblast povolenou, #212) a zákazník, každý za sebe.
 *
 * TODO(#213): v rozhovoru se zákazníkem s povolenou oblastí termínů smí parťák termín potvrdit
 * i podržet práci (zakladatel 3. 11. 2026: „Potvrdit i držet čas na práci“); hranice pak pustí
 * i parťáka s povolením oblasti v rozsahu zákazníka a potvrdí za stranu řemeslníka. Přijde
 * s nástroji zákaznického režimu a povolením (#58).
 */
final readonly class AssistantNeverConfirms implements HardLimit
{
    public function check(Actor $actor, Action $action): ?string
    {
        return $actor->kind === ActorKind::Assistant && ! $actor->actsForUser() && $action instanceof ConfirmAppointment
            ? 'Termín potvrzuje řemeslník a zákazník, parťák nikdy.'
            : null;
    }
}
