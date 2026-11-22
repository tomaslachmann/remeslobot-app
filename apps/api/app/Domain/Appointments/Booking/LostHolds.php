<?php

namespace App\Domain\Appointments\Booking;

use App\Domain\Appointments\Actions\ReleaseLostHold;
use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\Calendar\StoredAppointments;
use App\Domain\Appointments\Consumers\StaleQuestions;
use App\Domain\Appointments\Parties\Party;
use App\Domain\Calendar\AppointmentState;
use App\Support\Time\TimeRange;

/**
 * Podržení, která prohrála srážku s domluveným termínem: čekají na řemeslníka a překrývají jeho
 * čas, takže je už potvrdit nejde (zakladatel 3. 11. 2026, bod 8). Přesun téhož termínu mezi
 * ně nepatří, ten smí překrýt svůj původní. Nabídka řemeslníka (čeká na zákazníka) srážkou není
 * (review #185, S2); moje rozhodnutí (implementace) je, že se proto neuvolní.
 */
final readonly class LostHolds
{
    public function __construct(private StoredAppointments $appointments) {}

    /** @return list<string> */
    public function of(Appointment $winner): array
    {
        return $winner->state === AppointmentState::Agreed ? $this->ifAgreed($winner) : [];
    }

    /**
     * Podržení, která by srážku prohrála, kdyby se termín `$winner` v současném čase domluvil ({@see self::of()}):
     * karta řešení srážky je řemeslníkovi řekne dřív, než potvrzení schválí (review #1322 kolo 2, L3).
     *
     * @return list<string>
     */
    public function ifAgreed(Appointment $winner): array
    {
        return $this->appointments->heldIn($winner->worker_user_id, $winner->parts(), $this->except($winner));
    }

    /**
     * Kryl by se termín po domluvě s jiným čekajícím termínem pracovníka? Podržení, které čeká na
     * řemeslníka, by prohrálo ({@see self::of()}); nabídka nebo přesun řemeslníka, který čeká na
     * zákazníka, by už nešel potvrdit (`time_taken`). Obojí je srážka, kterou rozhoduje řemeslník,
     * ne parťák s povolením (zakladatel 3. 11. 2026, #352; review #348, kolo 3, B1). Čte se pod
     * zámkem pracovníka, po zápisu částí termínu.
     */
    public function collidesIfAgreed(Appointment $appointment): bool
    {
        return $this->pendingAgainst($appointment) !== [];
    }

    /**
     * Jiné čekající termíny pracovníka (podržení i nabídky a přesuny), se kterými by se termín po
     * domluvě kryl ({@see self::collidesIfAgreed()}); v pořadí začátku.
     *
     * @return list<string>
     */
    public function pendingAgainst(Appointment $appointment): array
    {
        return $this->pendingAgainstAt($appointment, $appointment->parts());
    }

    /**
     * Jiné čekající termíny pracovníka, se kterými by se termín kryl v čase `$ranges`, dřív než ho
     * dostane (karta „Jiný čas“ ho ověří předem, #1073).
     *
     * @param  list<TimeRange>  $ranges
     * @return list<string>
     */
    public function pendingAgainstAt(Appointment $appointment, array $ranges): array
    {
        return $this->appointments->pendingIn($appointment->worker_user_id, $ranges, $this->except($appointment));
    }

    /**
     * Prohrálo podržení srážku s termínem `$winner`? Po domluvě vítěze vždy ({@see self::of()}).
     * S vítězem, který ještě čeká, jen když srážku rozhodl aktér, který srážky rozhoduje
     * ({@see Party::decidesCollisions()}): řemeslník souhlasem s návrhem řešení srážky (#352; review #348, kolo 4,
     * S1; rozhodnutí manažera z „proste idealni asistent“). Čekající vítěz je jakýkoli čekající
     * termín, se kterým se podržení kryje ({@see self::pendingAgainst()}): nabídka řemeslníka jinému
     * zákazníkovi i jiné podržení, které čeká na řemeslníka; komu čas dá, rozhoduje řemeslník
     * (review #348, kolo 5, L2). Proti staré odpovědi chrání stažení otázky ({@see StaleQuestions}),
     * nové ověření překryvu tady a verze podržení z otázky ({@see ReleaseLostHold}).
     */
    public function lostTo(Appointment $hold, Appointment $winner, Party $decider): bool
    {
        return in_array($hold->id, $this->of($winner), true)
            || ($decider->decidesCollisions() && in_array($winner->id, $this->pendingAgainst($hold), true));
    }

    /**
     * Termín sám, jeho přesuny a termín, který sám nahrazuje: se svým časem se nesráží.
     *
     * @return list<string>
     */
    private function except(Appointment $appointment): array
    {
        /** @var list<string> $reschedules */
        $reschedules = Appointment::query()->where('replaces_appointment_id', $appointment->id)->pluck('id')->all();

        return [...$appointment->ownTimeIds(), ...$reschedules];
    }
}
