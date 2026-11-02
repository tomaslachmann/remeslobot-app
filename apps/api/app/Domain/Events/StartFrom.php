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

    /**
     * Transakce počátečního kurzoru jako výraz SQL (`seq` je vždy 0).
     */
    public function initialTxId(): string
    {
        return match ($this) {
            self::Beginning => "'0'::xid8",
            self::Now => 'pg_snapshot_xmin(pg_current_snapshot())',
        };
    }
}
