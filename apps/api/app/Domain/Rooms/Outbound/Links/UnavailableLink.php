<?php

namespace App\Domain\Rooms\Outbound\Links;

use RuntimeException;

/**
 * Adresu odkazu ve zprávě nejde složit ({@see MessageLinks::expand()}): zákazník by dostal mrtvý nebo cizí odkaz.
 * Taková zpráva neodejde: odeslání skončí `failed` s důvodem {@see self::REASON} (ne `unknown`, nový pokus by dopadl
 * stejně) a výloha ji vynechá; obojí chybu nahlásí.
 */
final class UnavailableLink extends RuntimeException
{
    /** Důvod neodeslání v `room_messages.status_reason`. */
    public const string REASON = 'link_unavailable';
}
