<?php

namespace App\Domain\Events;

/**
 * Odkud čte konzument, který ještě nemá kurzor.
 */
enum StartFrom
{
    /** Od první události v logu (projekce, které potřebují celou historii). */
    case Beginning;

    /** Od hranice nejstarší rozpracované transakce: co už je commitnuté, přeskočí (push). */
    case Now;

}
