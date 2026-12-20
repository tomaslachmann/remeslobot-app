<?php

namespace App\Domain\Drawer\Records\Documents;

/**
 * Co říká datum řádku faktury a nabídky pro aplikaci (#2066): jediný slovník pro řádky druhů `invoices` a `quotes`,
 * pro pohled „Vše“ i pro kontrakt. Slovo k dni (splatnost, platí do, platnost skončila) skládá aplikace.
 */
enum DocumentDateKind: string
{
    /** Splatnost faktury. */
    case Due = 'due';

    /** Platnost nabídky, která ještě platí. */
    case ValidUntil = 'valid_until';

    /** Platnost nabídky už skončila. */
    case Lapsed = 'lapsed';
}
