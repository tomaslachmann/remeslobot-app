<?php

namespace App\Domain\Appointments\Lifecycle;

/** Příkaz nad existujícím termínem, o kterém rozhoduje stavový automat ({@see Lifecycle}). */
enum Command: string
{
    case Confirm = 'confirm';
    case Propose = 'propose';
    case Decline = 'decline';
    case Release = 'release';
    case Cancel = 'cancel';
    case Expire = 'expire';
    /** Řemeslník odpověděl „Ještě počkat“: lhůta se jednou prodlouží. */
    case Extend = 'extend';
    /** Systém uvolní čekající přesun, jehož původní termín byl zrušen. */
    case DropReschedule = 'drop_reschedule';
    /** Systém uvolní podržení, jehož čas dostal jiný, domluvený termín. */
    case LoseCollision = 'lose_collision';
    /** Systém uvolní podržení, ke kterému řemeslník vrátil přiřazení zprávy, ze které vzniklo. */
    case ReleaseReturned = 'release_returned';
    /** Řemeslník (nebo Bára na jeho výslovný pokyn) zapíše termín domluvený se zákazníkem mimo aplikaci (#1598). */
    case RecordAgreed = 'record_agreed';
}
