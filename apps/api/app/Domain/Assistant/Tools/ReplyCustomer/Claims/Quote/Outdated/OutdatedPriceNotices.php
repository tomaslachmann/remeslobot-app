<?php

namespace App\Domain\Assistant\Tools\ReplyCustomer\Claims\Quote\Outdated;

use App\Domain\Assistant\Tools\ReplyCustomer\Claims\Quote\QuoteClaim;
use App\Domain\Assistant\Tools\ReplyCustomer\Rechecks\LostSupport\LostSupportNotice;
use App\Domain\Events\Consumer;
use App\Domain\Events\StartFrom;
use App\Domain\Events\StoredEvent;
use App\Domain\Quotes\Messages\Outdated\OutdatedQuoteNotices;
use App\Domain\Quotes\Quote;

/**
 * Zpráva s cenou nabídky (tvrzení {@see QuoteClaim}) neodešla, protože cena mezitím přestala platit
 * ({@see LostSupportNotice}): Bára to řekne řemeslníkovi u zákazníka (zakladatel 25. 12. 2026: „Neposlat a říct Vám to
 * (Doporučeno)“). O zprávě „Posílám nabídku“ mluví {@see OutdatedQuoteNotices}.
 */
final readonly class OutdatedPriceNotices implements Consumer
{
    /** `%s` je {@see OutdatedQuoteNotices::AGAIN} u opakovaného pokusu zprávy, o které se neví, jestli došla, jinak nic. */
    public const string CHANGED = 'Nabídka se mezitím změnila, tak zákazníkovi zpráva s cenou z původní verze %sneodešla. Napiš mi, co mu mám říct.';

    /** Totéž, když nabídku zákazník odmítl, řemeslník ji stáhl nebo jí skončila platnost. */
    public const string ENDED = 'Nabídka mezitím přestala platit, tak zákazníkovi zpráva s její cenou %sneodešla. Napiš mi, co mu mám říct.';

    public function __construct(private LostSupportNotice $notice) {}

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
        $this->notice->tell($event, QuoteClaim::NAME, "outdated_price:{$event->id}", function (array $claims, string $again): string {
            $quotes = Quote::query()->findMany(array_column($claims, 'quote_id'));
            $ended = $quotes->contains(fn (Quote $quote): bool => QuoteClaim::standingRevision($quote) === null);

            return sprintf($ended ? self::ENDED : self::CHANGED, $again);
        });
    }
}
