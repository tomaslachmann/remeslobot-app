<?php

namespace App\Domain\Company;

/** Stav členství; hodnoty hlídá také databázový CHECK. */
enum MembershipState: string
{
    case Pending = 'pending';
    case Active = 'active';
    /** Kostra po vymazaném účtu ve firmě, která běží dál (#1627): jen ID, na které odkazují termíny. Zapíše ji jen výmaz účtu. */
    case Erased = 'erased';
}
