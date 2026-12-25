<?php

namespace App\Domain\Assistant\Tools\ReplyCustomer\Rechecks\LostSupport;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\ConsumerActions;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\ExplainsLostSupport;
use App\Domain\Assistant\Tools\ReplyCustomer\ReplyClaims;
use App\Domain\Events\StoredEvent;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\TradesmanNotices;
use App\Domain\Quotes\Messages\Outdated\OutdatedQuoteNotices;
use App\Domain\Rooms\Outbound\Events\MessageStatusChanged;
use App\Domain\Rooms\RoomMessage;
use Closure;

/**
 * Zprávu zastavilo {@see LostSupportRecheck}: Bára to řekne řemeslníkovi u zákazníka (zakladatel 25. 12. 2026: „Neposlat
 * a říct Vám to (Doporučeno)“). Zákazníkovi se samo nic nepošle, co dál, rozhodne řemeslník. Větu dodá konzument druhu
 * tvrzení ({@see ExplainsLostSupport}), tady je jen to, co mají společné: kterého druhu se zastavení týká a že na jedno
 * zastavení je od druhu jedna zpráva, i když se událost zpracuje znovu.
 */
final readonly class LostSupportNotice
{
    public function __construct(private TradesmanNotices $notices, private Actions $actions, private ConsumerActions $consumerActions) {}

    /**
     * Řekne řemeslníkovi větu `$text` pod klíčem `$key`, když událost `$event` je zastavení zprávy kvůli tvrzení druhu
     * `$kind`. Běží v kontextu firmy události.
     *
     * @param  Closure(list<array<string, mixed>>, string): string  $text  dostane tvrzení druhu, kterých se zastavení týká, a {@see OutdatedQuoteNotices::AGAIN} u opakovaného pokusu zprávy, o které se neví, jestli došla, jinak nic
     */
    public function tell(StoredEvent $event, string $kind, string $key, Closure $text): void
    {
        if (! $event->is(MessageStatusChanged::class) || ($event->payload['reason'] ?? null) !== LostSupportRecheck::NAME) {
            return;
        }
        $message = RoomMessage::query()->find($event->aggregateId);
        if ($message === null || self::ofKind($message->claims ?? [], $kind) === []) {
            return;
        }
        $actor = Actor::system($event->companyId);
        // Text je z dnešního stavu: stejný klíč s jiným textem by byl konflikt a zasekl konzumenta.
        if ($this->actions->completed($actor, RaiseProposal::class, $key) !== null) {
            return;
        }
        // Zpráva může nést tvrzení víc druhů a mluví jen ten, jehož údaj neplatí. Když mezitím zase platí všechny, neví se
        // už který to byl, a řekne se to raději za každý.
        $lost = app(ReplyClaims::class)->lost($message->company_id, $message->room_id, $message->channel, $message->claims ?? []);
        $concerned = self::ofKind($lost === [] ? $message->claims ?? [] : $lost, $kind);
        $notice = $concerned === [] ? null : $this->notices->forJobOrRoom(null, $message->room_id, $text($concerned, $message->retries_unknown ? OutdatedQuoteNotices::AGAIN : ''), $key);
        if ($notice !== null) {
            $this->consumerActions->run($actor, $notice, $key);
        }
    }

    /**
     * @param  list<array<string, mixed>>  $claims
     * @return list<array<string, mixed>>
     */
    private static function ofKind(array $claims, string $kind): array
    {
        return array_values(array_filter($claims, fn (array $claim): bool => ($claim['kind'] ?? null) === $kind));
    }
}
