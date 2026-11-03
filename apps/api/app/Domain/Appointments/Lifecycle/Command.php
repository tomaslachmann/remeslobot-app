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
}
