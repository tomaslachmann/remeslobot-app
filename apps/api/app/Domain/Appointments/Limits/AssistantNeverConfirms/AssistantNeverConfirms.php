<?php

namespace App\Domain\Appointments\Limits\AssistantNeverConfirms;

use App\Domain\Actions\Action;
use App\Domain\Actions\Actor;
use App\Domain\Actions\ActorKind;
use App\Domain\Actions\HardLimit;
use App\Domain\Appointments\Actions\ConfirmAppointment;
use App\Domain\Appointments\Booking\CollisionGuard;

/**
 * Pevná hranice (datový model §9.1): parťák, který nejedná za uživatele (rozhovor se
 * zákazníkem), nepřevede termín do domluveného bez povolení oblasti. Potvrzuje řemeslník (sám,
 * nebo parťák za něj, když ho o to požádá nebo má oblast povolenou, #212) a zákazník, každý za
 * sebe. S povolením oblasti v rozsahu zákazníka termínu (strop brány, #344) potvrdí parťák i
 * v rozhovoru se zákazníkem, za stranu řemeslníka (zakladatel 3. 11. 2026: „Potvrdit i držet čas
 * na práci“).
 *
 * Termín, který se kryje s jiným čekajícím termínem pracovníka, parťák nepotvrdí ani s povolením:
 * srážku dvou zákazníků rozhodne řemeslník (zakladatel 3. 11. 2026: „Navrhnout optimalni reseni
 * a zeptat se jestli souhlasi nebo co chce zmenit zase brat v potaz vse“, #352). Tuto část hlídá
 * {@see CollisionGuard} v transakci potvrzení pod zámkem pracovníka, ne hranice před transakcí
 * (review #348, kolo 3, L1): jinak by souběžné podržení mezi kontrolou a potvrzením tiše prohrálo.
 */
final readonly class AssistantNeverConfirms implements HardLimit
{
    public function check(Actor $actor, Action $action): ?string
    {
        if ($actor->kind !== ActorKind::Assistant || $actor->actsForUser() || ! $action instanceof ConfirmAppointment) {
            return null;
        }

        return $actor->actsWithGrant() ? null : 'Termín potvrzuje řemeslník a zákazník, parťák jen s povolením oblasti.';
    }
}
