<?php

namespace App\Domain\CustomerPortal\Sharing\Quotes;

use App\Domain\CustomerPortal\Messages\PortalMessageRecipient;
use App\Domain\CustomerPortal\Sharing\SharedRecord;
use App\Domain\Quotes\Quote;
use App\Domain\Quotes\SentQuotes;

/**
 * Odeslaná nabídka ({@see SentQuotes::latest()}): odkaz zakázky nabídky pro jejího zákazníka, stejně jako zpráva
 * o odeslané nabídce. Nabídku, která ještě neodešla, stránka portálu neukazuje.
 */
final readonly class SharedQuote implements SharedRecord
{
    public function recipient(string $id): ?PortalMessageRecipient
    {
        $quote = Quote::query()->find($id);

        return $quote !== null && SentQuotes::latest($quote->id) !== null ? PortalMessageRecipient::ofJob($quote->job_id, $quote->id) : null;
    }
}
