<?php

namespace App\Domain\Quotes\Messages\Outdated;

use App\Domain\Actions\Actor;
use App\Domain\Actions\ConsumerActions;
use App\Domain\Events\Consumer;
use App\Domain\Events\StartFrom;
use App\Domain\Events\StoredEvent;
use App\Domain\Proposals\Informing\About;
use App\Domain\Proposals\Informing\AlwaysAlert;
use App\Domain\Proposals\TradesmanNotices;
use App\Domain\Quotes\Messages\Sent\QuoteSentAttachment;
use App\Domain\Quotes\Quote;
use App\Domain\Quotes\QuoteRevision;
use App\Domain\Quotes\Rechecks\StillAwaiting\QuoteStillAwaitingRecheck;
use App\Domain\Quotes\SentQuotes;
use App\Domain\Rooms\Outbound\Events\MessageStatusChanged;
use App\Domain\Rooms\RoomMessage;

/**
 * Schválená zpráva s nabídkou ráno neodešla, protože ji řemeslník mezitím upravil ({@see QuoteStillAwaitingRecheck}): Bára
 * mu to řekne u zakázky (zakladatel 25. 12. 2026: „Stáhnout, Bára řemeslníkovi řekne (Doporučeno)“). Jen dokud nová verze
 * čeká na odeslání: když ji už poslal, stará neodešla tiše a není co dodělat. Jedna zpráva na pokus o odeslání verze, i když
 * se událost zpracuje znovu: původní, kterou si po zahozené úpravě nechal poslat, může zastavit další úprava.
 */
final readonly class OutdatedQuoteNotices implements Consumer
{
    /** Když řemeslník úpravu místo toho zahodí, Bára se zeptá, jestli poslat původní (`ReturnedQuote`). `%s` je {@see AGAIN}, nebo nic. */
    public const string TEXT = 'Nabídka se po schválení změnila, tak zákazníkovi původní %sneodešla. Zpráva s nabídkou mu odejde, až pošleš novou verzi.';

    /** Opakovaný pokus zprávy, o které se neví, jestli došla (`retries_unknown`): první pokus zákazník možná dostal. */
    public const string AGAIN = 'znovu ';

    public function __construct(private TradesmanNotices $notices, private ConsumerActions $actions) {}

    public function name(): string
    {
        return 'quotes.outdated_notices';
    }

    public function startsAt(): StartFrom
    {
        return StartFrom::Now;
    }

    public function handle(StoredEvent $event): void
    {
        if (! $event->is(MessageStatusChanged::class) || ($event->payload['reason'] ?? null) !== QuoteStillAwaitingRecheck::NAME) {
            return;
        }
        /** @var array{attempt: int} $payload schéma typu události */
        $payload = $event->payload;
        $message = RoomMessage::query()->find($event->aggregateId);
        $revisionId = $message === null ? null : QuoteSentAttachment::revisionOf($message);
        $quoteId = $revisionId === null ? null : QuoteRevision::query()->whereKey($revisionId)->value('quote_id');
        if (! is_string($quoteId) || SentQuotes::latest($quoteId)?->id !== $revisionId || SentQuotes::withNewerVersion([$quoteId]) === []) {
            return;
        }
        $key = "quote:{$revisionId}:outdated_notice:{$payload['attempt']}";
        $notice = $this->notices->forJobOrRoom(Quote::query()->findOrFail($quoteId)->job_id, null, sprintf(self::TEXT, $message->retries_unknown ? self::AGAIN : ''), $key, About::always(AlwaysAlert::UnfinishedTask));
        if ($notice !== null) {
            $this->actions->run(Actor::system($event->companyId), $notice, $key);
        }
    }
}
