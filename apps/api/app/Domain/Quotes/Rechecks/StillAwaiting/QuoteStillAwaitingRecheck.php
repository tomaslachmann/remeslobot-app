<?php

namespace App\Domain\Quotes\Rechecks\StillAwaiting;

use App\Domain\Quotes\Messages\FollowUp\QuoteFollowUpKey;
use App\Domain\Quotes\Quote;
use App\Domain\Quotes\QuoteRevision;
use App\Domain\Quotes\SentQuotes;
use App\Domain\Rooms\Outbound\Rechecks\Recheck;
use App\Domain\Rooms\RoomMessage;

/**
 * Připomenutí nabídky z myšlení (#56) čeká na odeslání (tiché hodiny) a nabídka mezitím přestala čekat na zákazníka:
 * přijal ji, odmítl, řemeslník ji stáhl, padla se ztracenou zakázkou, odešla novější verze, nebo
 * novější verze čeká na odeslání ({@see SentQuotes::withNewerVersion()}). Zákazníkovi by přišla
 * připomínka věci, která už neplatí, proto neodejde. Verzi nese klíč zprávy ({@see QuoteFollowUpKey}); ostatních zpráv
 * se to netýká. Že zákazník mezitím napsal, hlídá obecné přeověření `customer_wrote`.
 */
final readonly class QuoteStillAwaitingRecheck implements Recheck
{
    /**
     * Důvod stažení. Znamená „tuhle verzi teď připomenout nejde“: když ji řemeslník jen upravuje, nabídka sama na
     * zákazníka čekat nepřestala.
     */
    public function name(): string
    {
        return 'quote_not_awaiting';
    }

    /** Připomínka nabídky, která už nečeká, neplatí ani se souhlasem řemeslníka. */
    public function askOnRetry(): bool
    {
        return false;
    }

    public function stillValid(RoomMessage $message): bool
    {
        $revisionId = QuoteFollowUpKey::revisionOf((string) $message->idempotency_key);
        if ($revisionId === null) {
            return true;
        }
        $quoteId = QuoteRevision::query()->whereKey($revisionId)->value('quote_id');
        $state = is_string($quoteId) ? Quote::query()->whereKey($quoteId)->value('state') : null;

        return $state === Quote::SENT && SentQuotes::latest((string) $quoteId)?->id === $revisionId
            && SentQuotes::withNewerVersion([(string) $quoteId]) === [];
    }
}
