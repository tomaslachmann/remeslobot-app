<?php

namespace App\Domain\HandoverProtocols\Messages;

use App\Domain\Actions\Actor;
use App\Domain\CustomerPortal\Messages\PortalMessageRecipient;
use App\Domain\CustomerPortal\Messages\PortalMessages;
use App\Domain\Events\Consumer;
use App\Domain\Events\StartFrom;
use App\Domain\Events\StoredEvent;
use App\Domain\HandoverProtocols\Events\HandoverProtocolPdfRendered;
use App\Domain\HandoverProtocols\HandoverProtocol;
use App\Domain\Jobs\JobCustomer;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\Events\MessageStatusChanged;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\RoomMessage;
use Illuminate\Support\Str;

/**
 * Podepsaný předávací protokol odejde zákazníkovi zakázky zprávou s odkazem do portálu (#1579, story #55 UC-8), až má
 * PDF: spouští ho událost `handover_protocol.pdf_rendered`, ne podpis. Render, který selže, zprávu nepošle; protokol
 * čeká k ručnímu ověření (`handover_protocol.pdf_render_failed`, #1952) a zpráva odejde, až PDF po opakování vznikne.
 *
 * Zpráva je zpráva Báry (zakladatel 12. 12. 2026: „Jako zpráva Báry (Doporučeno)“): posílá ji kód bez karty jako
 * následek podpisu, stejně jako potvrzení termínu (`CustomerConfirmations`), s původem `assistant`. Řídí se proto
 * dohodami („nikdy nezahajuj“), režimem „mluvím jen já“, tichými hodinami (v noci počká na ráno) i stropem. Odeslání
 * je sdílená cesta zpráv s odkazem ({@see PortalMessages}): kanál, kterým zákazníkovi jde psát teď (kanál místnosti,
 * bez místnosti zapsaný kontakt, #1921); zákazník se zákazem kontaktu ani bez kontaktu nic nedostane. Když zpráva
 * neodejde, ať hned při zařazení, nebo se později nedoručí či stáhne bez otázky řemeslníkovi, řemeslník se dozví proč
 * ({@see UnsentHandoverNotice}). Stažení s otázkou (strop, „mluvím jen já“ zapnuté po zařazení) mu řekne otázka.
 * Posílá ji systém firmy. Klíč zprávy je z protokolu, takže přehraná událost druhou zprávu nepošle.
 *
 * Začíná od nasazení: starší protokoly zprávu nedostanou (žádný backfill).
 */
final readonly class SendSignedHandoverProtocols implements Consumer
{
    private const string KEY_PREFIX = 'handover_protocol:';

    private const string KEY_SUFFIX = ':signed_message';

    public function __construct(private PortalMessages $messages, private UnsentHandoverNotice $notice) {}

    public function name(): string
    {
        return 'handover_protocols.send_signed';
    }

    public function startsAt(): StartFrom
    {
        return StartFrom::Now;
    }

    public function handle(StoredEvent $event): void
    {
        if ($event->is(MessageStatusChanged::class)) {
            $this->afterStatusChange($event);

            return;
        }
        if (! $event->is(HandoverProtocolPdfRendered::class)) {
            return;
        }
        $protocol = HandoverProtocol::query()->find($event->aggregateId);
        // PDF má jen podepsaný protokol (hlídá i databáze), takže protokol je podepsaný.
        if ($protocol === null) {
            return;
        }
        $recipient = new PortalMessageRecipient($protocol->job_id, JobCustomer::of($protocol->job_id), $protocol->id);
        $outcome = $this->messages->send(Actor::system($event->companyId), $recipient, HandoverSignedTemplate::NAME, self::key($protocol->id), $this->messages->defaultChannel($recipient), fn (): array => [], initiatedBy: InitiatedBy::Assistant);
        if ($outcome->code !== null) {
            $this->notice->tell($event->companyId, $protocol, $outcome->code);
        }
    }

    /** Klíč zprávy s podepsaným protokolem `$protocolId`: jedna zpráva na protokol. */
    public static function key(string $protocolId): string
    {
        return self::KEY_PREFIX.$protocolId.self::KEY_SUFFIX;
    }

    /**
     * Zařazená zpráva s protokolem se nedoručila, nebo se stáhla bez otázky řemeslníkovi (dohoda nebo zákaz kontaktu
     * až po zařazení, zákazník mezitím napsal): řemeslník se to dozví s důvodem stažení.
     */
    private function afterStatusChange(StoredEvent $event): void
    {
        $status = $event->payload['status'] ?? null;
        $withdrawnSilently = $status === OutboundStatus::Withdrawn->value && ($event->payload['ask'] ?? null) === null;
        if ($status !== OutboundStatus::Failed->value && ! $withdrawnSilently) {
            return;
        }
        $key = RoomMessage::query()->whereKey($event->aggregateId)->value('idempotency_key');
        $protocolId = is_string($key) && str_starts_with($key, self::KEY_PREFIX) && str_ends_with($key, self::KEY_SUFFIX)
            ? substr($key, strlen(self::KEY_PREFIX), -strlen(self::KEY_SUFFIX))
            : null;
        $protocol = $protocolId !== null && Str::isUuid($protocolId) ? HandoverProtocol::query()->find($protocolId) : null;
        $reason = $event->payload['reason'] ?? null;
        if ($protocol !== null) {
            $this->notice->tell($event->companyId, $protocol, is_string($reason) ? $reason : (string) $status);
        }
    }
}
