<?php

namespace App\Domain\Exports\Kinds\AccountantPack\Monthly;

use App\Domain\Events\Consumer;
use App\Domain\Events\StartFrom;
use App\Domain\Events\StoredEvent;
use App\Domain\Exports\CompanyExport;
use App\Domain\Exports\Messages\PackClaim;
use App\Domain\Exports\Messages\PackLink;
use App\Domain\Proposals\Subjects\Export\ExportSubject;
use App\Domain\Proposals\TradesmanNotices;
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
    private const string SENT = 'Balík pro účetní za %s odešel účetní e-mailem.';

    private const string UNSENT = 'Balík pro účetní za %s se nepodařilo odeslat.';

    public function __construct(private TradesmanNotices $notices, private MonthlyPackOffer $offer, private MonthlyPackNotice $monthly) {}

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
            $this->tell($export, "export:{$export->id}:unsent:{$message->id}", self::UNSENT);
        } elseif ($export->self_started && $this->offer->sentByAgreement($export, $message->idempotency_key)) {
            $inform = $this->monthly->inform($export->company_id);
            if ($inform !== Inform::Log) {
                $this->tell($export, "export:{$export->id}:sent", self::SENT, quiet: $inform !== Inform::Alert);
            }
        }
    }

    private function tell(CompanyExport $export, string $key, string $text, bool $quiet = false): void
    {
        $this->notices->raise($export->company_id, ExportSubject::NAME, $export->id, $key, fn (): string => sprintf($text, PackClaim::of($export)->spokenMonth()), $quiet);
    }
}
