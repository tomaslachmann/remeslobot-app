<?php

namespace App\Domain\Rooms\Outbound\Origins\Tradesman;

use App\Domain\Rooms\Outbound\Origins\MessageOrigin;

/**
 * Zprávu poslal parťák na pokyn řemeslníka („napiš mu…“, #43): odejde hned v kterémkoli
 * kanálu a do stropu se nepočítá.
 */
final readonly class TradesmanOrigin implements MessageOrigin
{
    public function name(): string
    {
        return 'tradesman';
    }

    public function heldByQuietHours(): bool
    {
        return false;
    }

    public function countsTowardLimit(): bool
    {
        return false;
    }

    public function rechecked(): bool
    {
        return false;
    }

    /** Zákaz platí jen pro Báru: řemeslník zákazníkovi psát smí (zakladatel 12. 11. 2026, #1038). */
    public function stoppedByContactRefusal(): bool
    {
        return false;
    }

    /** Zprávu píše řemeslník sám: dohoda se týká jen toho, co zahajuje Bára. */
    public function stoppedByAgreement(): bool
    {
        return false;
    }

    public function greets(): bool
    {
        return false;
    }

    /** Zpráva na pokyn řemeslníka (i diktát) kryje starší zprávy zákazníka. */
    public function answersCustomer(): bool
    {
        return true;
    }

    public function writtenByTradesman(): bool
    {
        return true;
    }
}
