<?php

namespace App\Domain\Appointments\Booking;

use App\Domain\Actions\Actor;
use App\Domain\Actions\Rejection;
use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\Calendar\StoredAppointments;
use App\Domain\Appointments\Consumers\TradesmanQuestions;
use App\Domain\Appointments\Parties\Parties;
use App\Domain\Appointments\Parties\Party;
use App\Support\Time\TimeRange;

/**
 * Srážku dvou zákazníků parťák nerozhodne sám ani s povolením oblasti (zakladatel 3. 11. 2026:
 * „Navrhnout optimalni reseni a zeptat se jestli souhlasi nebo co chce zmenit zase brat v potaz
 * vse“): čas, který se kryje s jiným čekajícím termínem pracovníka, nenabídne ani nepotvrdí
 * (`collides_with_hold`) a jeho podržení čeká na otázku řemeslníkovi ({@see self::collision()}).
 * Jestli aktér srážky rozhoduje, říká jeho modul strany ({@see Party::decidesCollisions()}). Volá
 * se po zápisu stavu nebo částí termínu, tedy pod zámkem pracovníka z hlídače částí, takže
 * souběžný termín téhož času uvidí; odmítnutí vrátí celou transakci akce.
 */
final readonly class CollisionGuard
{
    public function __construct(
        private LostHolds $lostHolds,
        private StoredAppointments $appointments,
        private Parties $parties,
    ) {}

    /** @throws Rejection */
    public function require(Party $party, Appointment $appointment): void
    {
        // TODO(#352): místo odmítnutí navrhnout řemeslníkovi řešení srážky; souhlasí, nebo ho změní.
        if (! $party->decidesCollisions() && $this->lostHolds->collidesIfAgreed($appointment)) {
            throw new Rejection('collides_with_hold', 'Čas se kryje s jiným čekajícím termínem; srážku rozhodne řemeslník.');
        }
    }

    /**
     * Jiný čekající termín, o jehož srážce s novým časem termínu rozhodne řemeslník otázkou
     * (`collides_with_appointment_id` v `appointment.requested`, {@see TradesmanQuestions}).
     * Vždy jiné podržení, které čeká na řemeslníka (rozhodnutí zakladatele 3 v #27). Nabídka nebo
     * přesun řemeslníka, který čeká na zákazníka, jen když termín čeká na stranu, za kterou aktér
     * sám potvrzuje, a aktér srážky nerozhoduje: podržení parťáka s povolením oblasti, které
     * {@see self::require()} srážkou nedomluvilo; bez otázky by čekalo a po lhůtě se tiše uvolnilo
     * (review #348, kolo 4, S1). Jinak nabídka srážkou není, o ní řemeslník rozhodl sám (review
     * #185, S2): podržení zákazníka mu přijde oznámením a podržení parťáka bez povolení návrhem brány.
     *
     * @param  list<TimeRange>  $ranges  nový čas termínu
     */
    public function collision(Actor $actor, Appointment $appointment, array $ranges): ?string
    {
        $party = $this->parties->of($actor);
        $ids = ! $party->decidesCollisions() && $party->side($actor)?->awaiting() === $appointment->state
            ? $this->lostHolds->pendingAgainst($appointment)
            : $this->appointments->heldIn($appointment->worker_user_id, $ranges, [$appointment->id]);

        return $ids[0] ?? null;
    }
}
