<?php

namespace App\Domain\Appointments\Booking;

use App\Domain\Actions\Rejection;
use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\Parties\Party;

/**
 * Srážku dvou zákazníků parťák nerozhodne sám ani s povolením oblasti (zakladatel 3. 11. 2026:
 * „Navrhnout optimalni reseni a zeptat se jestli souhlasi nebo co chce zmenit zase brat v potaz
 * vse“): čas, který se kryje s jiným čekajícím termínem pracovníka, nenabídne ani nepotvrdí
 * (`collides_with_hold`). Jestli aktér srážky rozhoduje, říká jeho modul strany
 * ({@see Party::decidesCollisions()}). Volá se po zápisu stavu nebo částí termínu, tedy pod
 * zámkem pracovníka z hlídače částí, takže souběžný termín téhož času uvidí; odmítnutí vrátí
 * celou transakci akce.
 */
final readonly class CollisionGuard
{
    public function __construct(private LostHolds $lostHolds) {}

    /** @throws Rejection */
    public function require(Party $party, Appointment $appointment): void
    {
        // TODO(#352): místo odmítnutí navrhnout řemeslníkovi řešení srážky; souhlasí, nebo ho změní.
        if (! $party->decidesCollisions() && $this->lostHolds->collidesIfAgreed($appointment)) {
            throw new Rejection('collides_with_hold', 'Čas se kryje s jiným čekajícím termínem; srážku rozhodne řemeslník.');
        }
    }
}
