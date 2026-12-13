<?php

namespace App\Domain\Quotes\Messages\QueuedLinks;

use App\Domain\Actions\ActionContext;
use App\Domain\Proposals\Commands\SendQuote\QuoteSentMessage;
use App\Domain\Quotes\Actions\WithdrawQuote;
use App\Domain\Quotes\JobStatus\DeclineQuotesOfLostJob;
use App\Domain\Quotes\Quote;
use App\Domain\Quotes\QuoteRevision;
use App\Domain\Rooms\Outbound\StatusChange;
use App\Domain\Rooms\RoomMessage;

/**
 * Zařazené zprávy s odkazem na odeslané verze nabídky ({@see QuoteSentMessage::key()}), které zákazníkovi ještě neodešly
 * (souhlas s odesláním v noci čeká na ráno). Nabídka, kterou už nejde přijmout, je stáhne, ať zákazníkovi neslibují,
 * že ji přijme: stažení řemeslníkem ({@see WithdrawQuote}) i ztráta zakázky ({@see DeclineQuotesOfLostJob}, #1534).
 * Stahuje stejně jako stažení odpovědí tahu ({@see StatusChange::withdrawQueued()}); co už se předává nebo odešlo, nechá být.
 */
final class QueuedQuoteLinks
{
    /** Volající drží zámek nabídky `$quote`; `$reason` je kód stažení zprávy (`status_reason`). */
    public static function withdraw(ActionContext $context, Quote $quote, string $reason): void
    {
        /** @var list<string> $revisions */
        $revisions = QuoteRevision::query()->where('quote_id', $quote->id)->whereNotNull('sent_at')->pluck('id')->all();
        $keys = array_map(QuoteSentMessage::key(...), $revisions);
        StatusChange::withdrawQueued($context, RoomMessage::query()->whereIn('idempotency_key', $keys), $reason);
    }
}
