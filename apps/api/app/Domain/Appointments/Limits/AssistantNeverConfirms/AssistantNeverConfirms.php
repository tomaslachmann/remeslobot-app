<?php

namespace App\Domain\Appointments\Limits\AssistantNeverConfirms;

use App\Domain\Actions\Action;
use App\Domain\Actions\Actor;
use App\Domain\Actions\ActorKind;
use App\Domain\Actions\HardLimit;
use App\Domain\Appointments\Actions\ConfirmAppointment;

/**
 * Pevná hranice (datový model §9.1): parťák, který nejedná za uživatele (rozhovor se
 * zákazníkem), nepřevede termín do domluveného bez povolení oblasti. Potvrzuje řemeslník (sám,
 * nebo parťák za něj, když ho o to požádá nebo má oblast povolenou, #212) a zákazník, každý za
 * sebe. S povolením oblasti v rozsahu zákazníka termínu (strop brány, #344) potvrdí parťák i
 * v rozhovoru se zákazníkem, za stranu řemeslníka (zakladatel 3. 11. 2026: „Potvrdit i držet čas
 * na práci“).
 */
final readonly class AssistantNeverConfirms implements HardLimit
{
    public function check(Actor $actor, Action $action): ?string
    {
        return $actor->kind === ActorKind::Assistant && ! $actor->actsForUser() && ! $actor->actsWithGrant() && $action instanceof ConfirmAppointment
            ? 'Termín potvrzuje řemeslník a zákazník, parťák jen s povolením oblasti.'
            : null;
    }
}
