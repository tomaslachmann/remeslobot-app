<?php

namespace App\Domain\Drawer\Searches;

/**
 * Jak je na tom hledání v šuplíku ({@see DrawerSearch}). Hodnotu hlídá CHECK tabulky.
 */
enum DrawerSearchState: string
{
    /** Bára hledá. */
    case Searching = 'searching';

    /** Bára odpověděla. */
    case Done = 'done';

    /** Bára to nedohledala: u hledání je věta, ať to řemeslník zkusí říct jinak. */
    case Failed = 'failed';

    /**
     * Řemeslník hledání zrušil.
     * TODO(#848): zrušení (`cancelled_at` i tenhle stav) nastavuje až akce `CancelDrawerSearch`.
     */
    case Cancelled = 'cancelled';
}
