<?php

namespace App\Domain\Assistant\Fallbacks\UnfinishedReply;

use App\Domain\Assistant\FallbackReason;
use App\Domain\Assistant\Fallbacks\FallbackModule;
use App\Domain\Assistant\UnfinishedReply;

/**
 * Odpověď modelu, která neskončila řádně (#1712, {@see UnfinishedReply}): useknutá, odmítnutá, nad kontextovým oknem,
 * nebo prázdná tam, kde ji režim čeká. Jako strop vrácených odpovědí: tah odvedl, co mohl, a skončí jako hotový;
 * řemeslník dostane předání místo ticha a zákazník šablonu předání, když ji režim posílá.
 */
final readonly class UnfinishedReplyFallback extends FallbackModule
{
    public function reason(): FallbackReason
    {
        return FallbackReason::UnfinishedReply;
    }

    public function failed(): bool
    {
        return false;
    }

    public function tellsCustomer(): bool
    {
        return true;
    }
}
