<?php

namespace App\Domain\Appointments;

/** Proč termín skončil uvolněním nebo zrušením (`appointments.end_reason`). */
enum EndReason: string
{
    /** Řemeslník nepotvrdil do lhůty. */
    case Expired = 'expired';
    /**
     * Zákazník nepotvrdil ani v lhůtě, kterou řemeslník jednou prodloužil (zakladatel 3. 11. 2026,
     * bod 7), nebo do začátku termínu (zakladatel k review #185, kolo 2).
     */
    case Unconfirmed = 'unconfirmed';
    /** Strana, na kterou termín čekal, ho odmítla. */
    case Declined = 'declined';
    /** Strana řemeslníka termín čekající na zákazníka uvolnila: on sám, nebo po lhůtě parťák podle dohody (#231). */
    case Released = 'released';
    /** Zákazník stáhl vlastní čekající žádost (rozhodnutí zakladatele k review #185, otázka 3). */
    case Withdrawn = 'withdrawn';
    /** Čekající přesun skončil se zrušeným původním termínem (zakladatel 3. 11. 2026, bod 2). */
    case OriginalCancelled = 'original_cancelled';
    /** Podržení prohrálo srážku: jeho čas dostal jiný, domluvený termín (zakladatel 3. 11. 2026, bod 8). */
    case LostCollision = 'lost_collision';
    /** Podržení vzniklo ze zprávy, která patřila někomu jinému, a řemeslník přiřazení vrátil (#692). */
    case AssignmentReturned = 'assignment_returned';
    /** Domluvený termín zrušila jedna ze stran. */
    case Cancelled = 'cancelled';
    /** Domluvený termín nahradil potvrzený přesun. */
    case Superseded = 'superseded';
}
