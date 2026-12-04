<?php

namespace App\Domain\Appointments\Booking;

use App\Domain\Actions\Actor;
use App\Domain\Actions\Rejection;
use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\Calendar\StoredAppointments;
use App\Domain\Appointments\Events\AppointmentRequested;
use App\Domain\Appointments\Parties\Parties;
use App\Domain\Appointments\Parties\Party;
use App\Domain\Events\EventLog;
use App\Domain\Events\StoredEvent;
use App\Support\Time\TimeRange;
use LogicException;

/**
 * Srážku dvou zákazníků parťák nerozhodne sám ani s povolením oblasti (zakladatel 3. 11. 2026:
 * „Navrhnout optimalni reseni a zeptat se jestli souhlasi nebo co chce zmenit zase brat v potaz
 * vse“): čas, který se kryje s jiným čekajícím termínem pracovníka, nenabídne ani nepotvrdí
 * (`collides_with_hold`) a jeho podržení čeká na návrh řešení z myšlení ({@see self::collision()}, #352).
 * Odmítnutí zůstává (#352, D4, místa 2 a 3): parťák nabídne jiný volný čas, nebo podržení čeká dál.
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
        private EventLog $events,
    ) {}

    /** @throws Rejection */
    public function require(Party $party, Appointment $appointment): void
    {
        if (! $party->decidesCollisions()) {
            $this->refuse($appointment);
        }
    }

    /**
     * Odmítne termín, který by se po domluvě kryl s jiným čekajícím termínem pracovníka, bez ohledu na aktéra. Zápis
     * domluveného mimo aplikaci (#1598) srážku nerozhoduje ani za řemeslníka: řemeslník řekl, s kým je domluvený, ne
     * co s čekajícím termínem jiného zákazníka. Ten by po domluvě tiše prohrál, proto se ho Bára nejdřív zeptá.
     *
     * @throws Rejection `collides_with_hold` s prvním termínem, se kterým se kryje (`collides_with_appointment_id`)
     */
    public function refuse(Appointment $appointment): void
    {
        $pending = $this->lostHolds->pendingAgainst($appointment);
        if ($pending !== []) {
            throw new Rejection('collides_with_hold', 'Čas se kryje s jiným čekajícím termínem; srážku rozhodne řemeslník.', ['collides_with_appointment_id' => $pending[0]]);
        }
    }

    /**
     * Jiný čekající termín, o jehož srážce s novým časem termínu rozhodne řemeslník podle návrhu řešení
     * z myšlení (`collides_with_appointment_id` v `appointment.requested`, který myšlení budí hned, #352).
     * Vždy jiné podržení, které čeká na řemeslníka (rozhodnutí zakladatele 3 v #27). Nabídka nebo
     * přesun řemeslníka, který čeká na zákazníka, jen když termín čeká na stranu, za kterou aktér
     * sám potvrzuje, a aktér srážky nerozhoduje: podržení parťáka s povolením oblasti, které
     * {@see self::require()} srážkou nedomluvilo; bez návrhu řešení by čekalo a po lhůtě se tiše uvolnilo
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

    /**
     * Srážky čekajících termínů `$appointments` pro složku myšlení (#352, review #1325 S1): ke každému čekajícímu
     * termínu nejvýš `$limit` jiných čekajících termínů pracovníka, se kterými se teď kryje a které jako srážku
     * určila {@see self::collision()}, když jeden z dvojice dostal svůj současný čas (`collides_with_appointment_id`
     * v posledním `appointment.requested` kteréhokoli z nich). Definice srážky je jen jedna: kdo čas nastavil
     * (parťák s povolením, zákazník, řemeslník) a v jakém pořadí, ze stavu termínů nepoznat, proto se čte její
     * výsledek, ne druhá kopie pravidla. Nabídka řemeslníka, kterou si jiný zákazník podrží odkazem, tak srážkou
     * není; domluvený termín srážku nemá. Překryvy, události i druhé termíny se načtou jedním dotazem pro všechny.
     * Událost jmenuje jen první překrytý termín: u tří podržení na jeden čas po stažení toho prvního zbylá dvojice
     * `collides_with` nemá; řemeslník má k oběma podržením jejich karty (review #1325 kolo 2, L1).
     *
     * @param  list<Appointment>  $appointments
     * @return array<string, list<Appointment>> podle ID termínu, v pořadí začátku; termín bez srážky chybí
     */
    public function standing(array $appointments, int $limit): array
    {
        $overlaps = $this->appointments->pendingOverlaps(array_map(fn (Appointment $appointment) => $appointment->id, $appointments));
        if ($overlaps === []) {
            return [];
        }
        $named = array_map(
            fn (StoredEvent $event) => $event->payload['collides_with_appointment_id'] ?? null,
            $this->events->latestOf(AppointmentRequested::class, array_values(array_unique([...array_keys($overlaps), ...array_merge(...array_values($overlaps))]))),
        );
        $standing = [];
        foreach ($overlaps as $id => $others) {
            $colliding = array_values(array_filter($others, fn (string $other) => ($named[$id] ?? null) === $other || ($named[$other] ?? null) === $id));
            if ($colliding !== []) {
                $standing[$id] = array_slice($colliding, 0, $limit);
            }
        }
        if ($standing === []) {
            return [];
        }
        $loaded = Appointment::query()->whereIn('id', array_merge(...array_values($standing)))->get()->keyBy('id');

        return array_map(fn (array $ids) => array_map(fn (string $other) => $loaded->get($other) ?? throw new LogicException("Termín {$other} srážky chybí."), $ids), $standing);
    }
}
