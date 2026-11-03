<?php

namespace App\Domain\Appointments\Limits\AssistantLeavesCollisions;

use App\Domain\Actions\Action;
use App\Domain\Actions\Actor;
use App\Domain\Actions\ActorKind;
use App\Domain\Actions\AggregateLookup;
use App\Domain\Actions\HardLimit;
use App\Domain\Appointments\Actions\ConfirmAppointment;
use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\Booking\LostHolds;

/**
 * Pevná hranice (manažer k review #348, kolo 2, B2): parťák, který nejedná za uživatele, nepotvrdí
 * termín, jehož domluva by uvolnila jiné čekající podržení (prohraná srážka). Srážku rozhodne
 * řemeslník otázkou s doporučením, že dřívější podržení čas dostane (#27, rozhodnutí 3). Platí
 * i s povolením oblasti: povolení v rozsahu jednoho zákazníka nesmí měnit termín jiného.
 *
 * Kontroluje se před transakcí akce, bez zámku pracovníka. Podržení, které vznikne souběžně
 * mezi kontrolou a potvrzením, je pozdější než potvrzovaný termín, takže prohraje i podle #27.
 * Jestli smí parťák s povolením srážky řešit sám, je otevřená otázka pro zakladatele (PR #348).
 */
final readonly class AssistantLeavesCollisions implements HardLimit
{
    public function __construct(private LostHolds $lostHolds) {}

    public function check(Actor $actor, Action $action): ?string
    {
        if ($actor->kind !== ActorKind::Assistant || $actor->actsForUser() || ! $action instanceof ConfirmAppointment) {
            return null;
        }

        return $this->lostHolds->ifAgreed(AggregateLookup::find(Appointment::class, $action->appointmentId)) === []
            ? null
            : 'Termín se kryje s jiným čekajícím podržením; srážku rozhodne řemeslník.';
    }
}
