<?php

namespace App\Domain\HandoverProtocols\Messages;

use App\Domain\CustomerPortal\Messages\PortalLinkSharing;
use App\Domain\CustomerPortal\Messages\PortalMessageOutcome;
use App\Domain\HandoverProtocols\HandoverProtocol;
use App\Domain\Proposals\Commands\Outcome\PortalMessageWording;
use App\Domain\Proposals\Informing\About;
use App\Domain\Proposals\Informing\AlwaysAlert;
use App\Domain\Proposals\Subjects\Job\JobSubject;
use App\Domain\Proposals\Types\Notice\NoticeOnce;
use App\Domain\Rooms\Channels\Channels;
use App\Domain\Rooms\Outbound\Actions\ClaimMessage;
use App\Domain\Rooms\Outbound\RefuseOutbound;

/**
 * Podepsaný předávací protokol zákazníkovi neodešel a Bára to řekne řemeslníkovi (#1579, zakladatel 12. 12. 2026:
 * „Jako zpráva Báry (Doporučeno)“: „když neodejde, řemeslník se dozví proč“): stejně jako nedoručené potvrzení
 * termínu (`UndeliveredConfirmation`) zprávou řemeslníkovi (`notice`) přes {@see NoticeOnce}, nad zakázkou protokolu.
 * Jedna na protokol, ať neodešla už při zařazení, nebo se stáhla či nedoručila až potom. Důvod říká věta podle kódu
 * přes {@see PortalMessageWording}, jako věta souhlasu u faktury a nabídky; kód, který věty nemají, dá obecnou větu.
 */
final readonly class UnsentHandoverNotice
{
    /** S kanálem se zpráva řemeslníkovi neskládá (posílá se jen o neodeslané); věta je tu jen pro tvar {@see PortalMessageWording}. */
    private const string SENT = 'Podepsaný předávací protokol odchází zákazníkovi %s.';

    /** Proč protokol neodešel, podle kódu {@see PortalMessageOutcome} nebo důvodu stažení zprávy. */
    private const array UNSENT = [
        PortalMessageOutcome::CUSTOMER_REFUSED => 'Podepsaný předávací protokol zákazníkovi neodešel: řekl, ať mu nepíšeme.',
        ClaimMessage::CONTACT_REFUSED => 'Podepsaný předávací protokol zákazníkovi neodešel: řekl, ať mu nepíšeme.',
        PortalMessageOutcome::NO_CONTACT => 'Podepsaný předávací protokol zákazníkovi neodešel: nemá kontakt, kudy mu ho poslat.',
        PortalMessageOutcome::UNREACHABLE => 'Podepsaný předávací protokol zákazníkovi neodešel'.PortalLinkSharing::NOT_SENT,
        ClaimMessage::AGREEMENT_FORBIDS => 'Podepsaný předávací protokol zákazníkovi neodešel: podle dohody mu z vlastní iniciativy nepíšu.',
        ClaimMessage::AGREEMENT_ASKS => 'Podepsaný předávací protokol zákazníkovi neodešel: podle dohody se tě mám nejdřív zeptat.',
        ClaimMessage::SILENT_MODE => 'Podepsaný předávací protokol zákazníkovi neodešel: je v režimu „mluvím jen já“.',
        ClaimMessage::INITIATION_CLOSED => 'Podepsaný předávací protokol zákazníkovi neodešel: psaní zákazníkům z vlastní iniciativy mám vypnuté.',
        RefuseOutbound::UNREACHABLE_CHANNEL => 'Podepsaný předávací protokol zákazníkovi neodešel: teď mu ho nejde doručit.',
    ];

    /** Jiný kód (selhání odeslání, nedoručená zpráva, stažení z jiného důvodu). */
    private const string OTHERWISE = 'Podepsaný předávací protokol zákazníkovi neodešel.';

    public function __construct(private NoticeOnce $notices, private Channels $channels) {}

    /** Řekne řemeslníkovi firmy `$companyId`, že protokol `$protocol` zákazníkovi neodešel s kódem `$code`. */
    public function tell(string $companyId, HandoverProtocol $protocol, string $code): void
    {
        $wording = new PortalMessageWording(self::SENT, self::UNSENT, self::OTHERWISE);

        $this->notices->raise($companyId, JobSubject::NAME, $protocol->job_id, "handover_protocol:{$protocol->id}:unsent_notice", About::always(AlwaysAlert::UnfinishedTask), fn (): ?string => $wording->phrase($this->channels, null, $code));
    }
}
