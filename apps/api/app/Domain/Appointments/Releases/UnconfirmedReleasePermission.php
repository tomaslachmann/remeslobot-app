<?php

namespace App\Domain\Appointments\Releases;

use App\Domain\Actions\Actor;
use App\Domain\Actions\Risk\RiskDecision;
use App\Domain\Actions\Risk\RiskPolicy;
use App\Domain\Appointments\Actions\ReleaseAppointment;
use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\Consumers\UnconfirmedAppointments;
use App\Domain\Rules\Activities\Activities;

/**
 * Smí Bára nepotvrzený termín před jeho začátkem uvolnit sama? Jediná podmínka pro uvolnění po lhůtě i po prodloužené lhůtě a pro
 * to, co karta otázky slíbí ({@see UnconfirmedAppointments}, časovač ReleaseUnconfirmed): uvolňování je zapnuté
 * ({@see UnconfirmedRelease}) a dohoda o termínech ho povolí. „Ještě počkat“ je prodloužení čekání, ne souhlas s uvolněním
 * (zakladatel 31. 12. 2026: „Navazující automatické úkony se znovu řídí platnými dohodami.“, #2540).
 */
final readonly class UnconfirmedReleasePermission
{
    public function __construct(private Activities $activities, private RiskPolicy $policy) {}

    /** Povolující rozhodnutí, nebo `null`, když termín drží. Čte ve firmě z kontextu volajícího. */
    public function of(Appointment $appointment): ?RiskDecision
    {
        if (! $this->activities->enabled(UnconfirmedRelease::NAME)) {
            return null;
        }
        $decision = $this->policy->decideAction(Actor::assistant($appointment->company_id), new ReleaseAppointment($appointment->id, $appointment->version));

        return $decision->granted ? $decision : null;
    }
}
