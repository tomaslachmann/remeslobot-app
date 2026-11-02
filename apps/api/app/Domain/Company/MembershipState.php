<?php

namespace App\Domain\Company;

/** Stav pozvánky do firmy; hodnoty hlídá také databázový CHECK. */
enum MembershipState: string
{
    case Pending = 'pending';
    case Active = 'active';
}
