<?php

namespace App\Domain\Assistant\Tools\ReplyCustomer\Claims\Quote\Outdated;

use App\Domain\Assistant\Tools\ReplyCustomer\Claims\Quote\QuoteClaim;
use App\Domain\Assistant\Tools\ReplyCustomer\Rechecks\LostSupport\LostSupportRecheck;
use App\Domain\Events\Consumer;
use App\Domain\Events\StartFrom;
use App\Domain\Events\StoredEvent;
use App\Domain\Proposals\Subjects\Room\RoomSubject;
use App\Domain\Proposals\TradesmanNotices;
use App\Domain\Quotes\Messages\Outdated\OutdatedQuoteNotices;
use App\Domain\Quotes\Quote;
use App\Domain\Rooms\Outbound\Events\MessageStatusChanged;
use App\Domain\Rooms\RoomMessage;

/**
 * Zpráva s cenou nabídky (tvrzení {@see QuoteClaim}) neodešla, protože cena mezitím přestala platit
 * ({@see LostSupportRecheck}): Bára to řekne řemeslníkovi u zákazníka (zakladatel 25. 12. 2026: „Neposlat a říct Vám to
 * (Doporučeno)“). Zákazníkovi se samo nic nepošle, co dál, rozhodne řemeslník. Jedna zpráva na stažení, i když se událost
 * zpracuje znovu. O zprávě „Posílám nabídku“ mluví {@see OutdatedQuoteNotices}.
 */
final readonly class OutdatedPriceNotices implements Consumer
{
    /** `%s` je {@see OutdatedQuoteNotices::AGAIN} u opakovaného pokusu zprávy, o které se neví, jestli došla, jinak nic. */
    public const string CHANGED = 'Nabídka se mezitím změnila, tak zákazníkovi zpráva s cenou z původní verze %sneodešla. Napiš mi, co mu mám říct.';

    /** Totéž, když nabídku zákazník odmítl, řemeslník ji stáhl nebo jí skončila platnost. */
    public const string ENDED = 'Nabídka mezitím přestala platit, tak zákazníkovi zpráva s její cenou %sneodešla. Napiš mi, co mu mám říct.';

    public function __construct(private TradesmanNotices $notices) {}

    public function name(): string
    {
        return 'assistant.outdated_price_notices';
    }

    public function startsAt(): StartFrom
    {
        return StartFrom::Now;
    }

    public function handle(StoredEvent $event): void
    {
        if (! $event->is(MessageStatusChanged::class) || ($event->payload['reason'] ?? null) !== LostSupportRecheck::NAME) {
            return;
        }
        $message = RoomMessage::query()->find($event->aggregateId);
        $quoted = array_filter($message->claims ?? [], fn (array $claim): bool => ($claim['kind'] ?? null) === QuoteClaim::NAME);
        if ($message === null || $quoted === []) {
            return;
        }
        $this->notices->raise($event->companyId, RoomSubject::NAME, $message->room_id, "outdated_price:{$event->id}", function () use ($message, $quoted): string {
            $quotes = Quote::query()->findMany(array_column($quoted, 'quote_id'));
            $ended = $quotes->contains(fn (Quote $quote): bool => QuoteClaim::standingRevision($quote) === null);

            return sprintf($ended ? self::ENDED : self::CHANGED, $message->retries_unknown ? OutdatedQuoteNotices::AGAIN : '');
        });
    }
}
