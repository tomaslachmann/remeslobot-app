<?php

namespace App\Domain\Jobs\Briefs;

/**
 * Strana zápisu poptávky (#1580): kdo zápis napsal a komu patří. Zákazník smí vidět jen {@see self::Customer};
 * {@see self::Company} je zápis firmy (poznámky řemeslníka a Báry na straně firmy) a ven z firmy nejde.
 */
enum BriefSide: string
{
    /** Část z rozhovoru se zákazníkem; smí ji vidět zákazník. */
    case Customer = 'customer';

    /** Zápis firmy; zákazník ho nevidí. */
    case Company = 'company';

    /** Smí tuhle část vidět zákazník? */
    public function visibleToCustomer(): bool
    {
        return $this === self::Customer;
    }
}
