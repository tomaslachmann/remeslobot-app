<?php

namespace App\Domain\Quotes\Rechecks\StillAwaiting;

use App\Domain\Quotes\Messages\FollowUp\QuoteFollowUpKey;
use App\Domain\Quotes\Messages\Outdated\OutdatedQuoteNotices;
use App\Domain\Quotes\Messages\Sent\QuoteSentAttachment;
use App\Domain\Quotes\Quote;
use App\Domain\Quotes\QuoteRevision;
use App\Domain\Quotes\SentQuotes;
use App\Domain\Rooms\Outbound\Rechecks\ExplainsStop;
use App\Domain\Rooms\Outbound\Rechecks\RechecksEveryOrigin;
use App\Domain\Rooms\RoomMessage;

/**
 * Zpráva s cenou určité verze nabídky, připomenutí z myšlení (#56) nebo schválená „Posílám nabídku“ i s PDF (#1530), čeká
 * na odeslání (tiché hodiny) a nabídka mezitím přestala čekat na zákazníka: přijal ji, odmítl, řemeslník ji stáhl, padla
 * se ztracenou zakázkou, odešla novější verze, nebo novější verze čeká na odeslání ({@see SentQuotes::withNewerVersion()}).
 * Zákazníkovi by přišla cena, která už neplatí, proto neodejde. Verzi nese klíč zprávy ({@see QuoteFollowUpKey},
 * {@see QuoteSentAttachment::revisionOf()}); ostatních zpráv se to netýká. Rozhoduje se až při odeslání, takže úprava,
 * kterou řemeslník do rána zahodil, zprávu nezastaví. Že „Posílám nabídku“ neodešla, řekne řemeslníkovi
 * {@see OutdatedQuoteNotices}. Že zákazník mezitím napsal, hlídá obecné přeověření `customer_wrote`.
 */
final readonly class QuoteStillAwaitingRecheck implements ExplainsStop, RechecksEveryOrigin
{
    public const string NAME = 'quote_not_awaiting';

    /**
     * Důvod stažení. Znamená „tuhle verzi teď poslat nejde“: když ji řemeslník jen upravuje, nabídka sama na
     * zákazníka čekat nepřestala.
     */
    public function name(): string
    {
        return self::NAME;
    }

    /** Zpráva o nabídce, která už nečeká, neplatí ani se souhlasem řemeslníka. */
    public function askOnRetry(): bool
    {
        return false;
    }

    /** TODO(#746): text pro model bez evalu. */
    public function whyNotSent(): string
    {
        return 'Neodešla, protože řemeslník nabídku mezitím změnil, nebo už na zákazníka nečekala.';
    }

    public function stillValid(RoomMessage $message): bool
    {
        $revisionId = QuoteFollowUpKey::revisionOf((string) $message->idempotency_key) ?? QuoteSentAttachment::revisionOf($message);
        if ($revisionId === null) {
            return true;
        }
        $quoteId = QuoteRevision::query()->whereKey($revisionId)->value('quote_id');
        $state = is_string($quoteId) ? Quote::query()->whereKey($quoteId)->value('state') : null;

        return $state === Quote::SENT && SentQuotes::latest((string) $quoteId)?->id === $revisionId
            && SentQuotes::withNewerVersion([(string) $quoteId]) === [];
    }
}
