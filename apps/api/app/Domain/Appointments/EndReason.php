<?php

namespace App\Domain\Appointments;

/** Proč termín skončil uvolněním nebo zrušením (`appointments.end_reason`). */
enum EndReason: string
{
    /** Řemeslník nepotvrdil do lhůty. */
    case Expired = 'expired';
    /** Strana, na kterou termín čekal, ho odmítla. */
    case Declined = 'declined';
    /** Řemeslník termín čekající na zákazníka uvolnil. */
    case Released = 'released';
    /** Domluvený termín zrušila jedna ze stran. */
    case Cancelled = 'cancelled';
    /** Zákazník stáhl vlastní čekající žádost (rozhodnutí zakladatele k review #185, otázka 3). */
    case Withdrawn = 'withdrawn';
    /** Domluvený termín nahradil potvrzený přesun. */
    case Superseded = 'superseded';
}
