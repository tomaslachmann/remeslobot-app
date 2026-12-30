<?php

namespace App\Domain\Exports\MonthlyPack;

use App\Domain\Company\Persona\AssistantPersonas;
use App\Domain\Events\Consumer;
use App\Domain\Events\StartFrom;
use App\Domain\Events\StoredEvent;
use App\Domain\Exports\AnnounceExport;
use App\Domain\Exports\CompanyExport;
use App\Domain\Exports\Messages\PackClaim;
use App\Domain\Exports\Messages\PackLink;
use App\Domain\Exports\Messages\PackNotes;
use App\Domain\Proposals\Proposal;
use App\Domain\Rooms\Outbound\Events\MessageStatusChanged;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\RoomMessage;
use App\Domain\Rules\Authorization\Inform;
use Illuminate\Support\Arr;

/**
 * Jak dopadl e-mail účetní s balíkem (#2538). Když definitivně neodejde nebo se nedoručí, řemeslník se to
 * dozví vždy, i když o balících vědět nechce (scénář 19). O balíku, který Bára poslala sama podle dohody, mu řekne i to, že
 * odešel, a jestli o něm dá vědět, říkají dohody: potichu je jen v aplikaci, a když vědět nechce, úspěch zůstane v deníku. Opakování po dočasné chybě
 * patří dispečerovi zpráv a tady se neřeší; stažení, na které se Bára ptá sama, taky ne.
 */
final readonly class MonthlyPackDelivery implements Consumer
{
    private const string SENT = 'Balík pro účetní za %s odešel e-mailem.';

    /** Tykání a vykání. Znění zakladatel 30. 12. 2026. */
    private const array UNSENT = ['Balík za %s se účetní nepodařilo doručit. Když budeš chtít, pošlu ho znovu.', 'Balík za %s se účetní nepodařilo doručit. Když budete chtít, pošlu ho znovu.'];

    public function __construct(private AnnounceExport $announce, private MonthlyPackOffer $offer, private AssistantPersonas $personas) {}

    public function name(): string
    {
        return 'exports.monthly_pack_delivery';
    }

    public function startsAt(): StartFrom
    {
        return StartFrom::Now;
    }

    public function handle(StoredEvent $event): void
    {
        if (! $event->is(MessageStatusChanged::class)) {
            return;
        }
        $status = OutboundStatus::from(Arr::string($event->payload, 'status'));
        $dropped = $status === OutboundStatus::Failed || ($status === OutboundStatus::Withdrawn && ($event->payload['ask'] ?? null) === null);
        if (! $dropped && $status !== OutboundStatus::Sent) {
            return;
        }
        $message = RoomMessage::query()->whereKey($event->aggregateId)->where('link_kind', PackLink::NAME)->first();
        $export = $message === null ? null : CompanyExport::query()->find($message->link_ref);
        if ($message === null || $export === null) {
            return;
        }
        if ($dropped) {
            $this->announce->notice($export, self::text($this->personas->of($export->company_id)->tradesmanAddress->pick(...self::UNSENT), $export), about: self::about($message));

            return;
        }
        $inform = $this->offer->informOfSent($export, $message->idempotency_key);
        // Neúplný balík je problém jako nepovedené odeslání: řemeslník ho uslyší vždycky (zakladatel 30. 12. 2026: „Ano, i na telefon“).
        $inform = $inform !== null && $export->missing > 0 ? Inform::Alert : $inform;
        if ($inform !== null && $inform !== Inform::Log) {
            $this->announce->notice($export, self::text(self::SENT, $export).PackNotes::of($export), $inform, 'sent');
        }
    }

    /**
     * Zprávy z `$messages`, o jejichž nedoručení už řemeslník dostal oznámení, podle ID: Bára mu o nich nepíše podruhé.
     *
     * @param  list<RoomMessage>  $messages
     * @return array<string, true>
     */
    public static function told(array $messages): array
    {
        $keys = [];
        foreach ($messages as $message) {
            if ($message->link_kind === PackLink::NAME) {
                $keys[$message->id] = AnnounceExport::key((string) $message->link_ref, self::about($message));
            }
        }
        if ($keys === []) {
            return [];
        }
        $raised = Proposal::query()->whereIn('idempotency_key', $keys)->pluck('id', 'idempotency_key')->all();

        return array_map(fn (): bool => true, array_filter($keys, fn (string $key): bool => isset($raised[$key])));
    }

    private static function about(RoomMessage $message): string
    {
        return "unsent:{$message->id}";
    }

    private static function text(string $text, CompanyExport $export): string
    {
        return sprintf($text, PackClaim::of($export)->spokenMonth());
    }
}
