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

/**
 * Podepsaný předávací protokol odejde zákazníkovi zakázky zprávou s odkazem do portálu (#1579, story #55 UC-8), až má
 * PDF: spouští ho událost `handover_protocol.pdf_rendered`, ne podpis. Render, který selže, zprávu nepošle; protokol
 * čeká k ručnímu ověření (`handover_protocol.pdf_render_failed`, #1952) a zpráva odejde, až PDF po opakování vznikne.
 *
 * Odeslání je sdílená cesta zpráv s odkazem ({@see PortalMessages}): kanál, kterým zákazníkovi jde psát teď (kanál
 * místnosti, bez místnosti zapsaný kontakt, #1921), zákazník se zákazem kontaktu ani bez kontaktu nic nedostane
 * a zůstane stopa s důvodem. Souhlas je podpis zákazníka na telefonu řemeslníka (#1579: „souhlas zákazníka je
 * podpis“), proto karta nevzniká a zpráva má původ `tradesman` jako faktura po souhlasu; jako následek úkonu v noci
 * počká na ráno. Posílá ji systém firmy. Klíč zprávy je z protokolu, takže přehraná událost druhou zprávu nepošle.
 *
 * Začíná od nasazení: starší protokoly zprávu nedostanou (žádný backfill).
 */
final readonly class SendSignedHandoverProtocols implements Consumer
{
    public function __construct(private PortalMessages $messages) {}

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
        if (! $event->is(HandoverProtocolPdfRendered::class)) {
            return;
        }
        $protocol = HandoverProtocol::query()->find($event->aggregateId);
        // PDF má jen podepsaný protokol (hlídá i databáze), takže protokol je podepsaný.
        if ($protocol === null) {
            return;
        }
        $recipient = new PortalMessageRecipient($protocol->job_id, JobCustomer::of($protocol->job_id), $protocol->id);
        $this->messages->send(Actor::system($event->companyId), $recipient, HandoverSignedTemplate::NAME, self::key($protocol->id), $this->messages->defaultChannel($recipient), fn (): array => [], followUp: true);
    }

    /** Klíč zprávy s podepsaným protokolem `$protocolId`: jedna zpráva na protokol. */
    public static function key(string $protocolId): string
    {
        return "handover_protocol:{$protocolId}:signed_message";
    }
}
