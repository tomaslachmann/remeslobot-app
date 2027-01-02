<?php

namespace App\Domain\Assistant\FollowUp;

use App\Domain\Company\Persona\AssistantPersonas;
use App\Domain\Company\Persona\TradesmanAddress;
use App\Domain\Proposals\Informing\About;
use App\Domain\Proposals\Informing\AlwaysAlert;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Subjects\Room\RoomSubject;
use App\Domain\Proposals\Types\Notice\NoticeOnce;

/**
 * Řemeslník odpověděl na kartu (tlačítkem #810 nebo vlastními slovy #827), ale Bára to zákazníkovi předat
 * nemůže, a tak mu řekne proč: zprávou řemeslníkovi (`notice`), stejně jako u termínu, který zákazník
 * nedostal (#673). Po odpovědi na kartě žádný její tah neběží, takže to řekne zpráva. Jedna na kartu,
 * i když se událost zpracuje znovu.
 */
final readonly class UnrelayedAnswer
{
    private const array ANSWER = ['Tvoji', 'Vaši'];

    /** Proč to nešlo a co dál, podle překážky ({@see CustomerFollowUp::obstacle()}). */
    private const array WHY = [
        CustomerFollowUp::SILENT => ['máš nastavené, že tomuhle zákazníkovi píšeš jen ty. Napiš nebo zavolej, ať to ví.', 'máte nastavené, že tomuhle zákazníkovi píšete jen vy. Napište nebo zavolejte, ať to ví.'],
        CustomerFollowUp::NO_PERSON => ['nevím, kdo v téhle místnosti je, takže mu nemám jak napsat. Jestli na něj máš kontakt, ozvi se mu.', 'nevím, kdo v téhle místnosti je, takže mu nemám jak napsat. Jestli na něj máte kontakt, ozvěte se mu.'],
        CustomerFollowUp::NO_INPUT => ['zpráva, na kterou mám odpovědět, už tu není. Napiš nebo zavolej, ať to ví.', 'zpráva, na kterou mám odpovědět, už tu není. Napište nebo zavolejte, ať to ví.'],
        CustomerFollowUp::SILENT_CONTACT => ['máš nastavené, že s tímhle zákazníkem mluvíš jen ty, a platí to i pro lidi, kteří píšou za něj. Napiš nebo zavolej, ať to ví.', 'máte nastavené, že s tímhle zákazníkem mluvíte jen vy, a platí to i pro lidi, kteří píšou za něj. Napište nebo zavolejte, ať to ví.'],
        CustomerFollowUp::CONTACT_PERSON => ['když za zákazníka píše někdo jiný, sama od sebe mu tvoji odpověď nepošlu. Řekni mi v rozhovoru, ať mu to napíšu, nebo zavolej.', 'když za zákazníka píše někdo jiný, sama od sebe mu vaši odpověď nepošlu. Řekněte mi v rozhovoru, ať mu to napíšu, nebo zavolejte.'],
        CustomerFollowUp::BOTH_WROTE => ['psali mi k tomu každý zvlášť a nevím, komu z nich odpověď patří. Řekni mi v rozhovoru, co mám komu napsat, nebo zavolej.', 'psali mi k tomu každý zvlášť a nevím, komu z nich odpověď patří. Řekněte mi v rozhovoru, co mám komu napsat, nebo zavolejte.'],
    ];

    /** Překážka, kterou věty výše neznají: řemeslník se dozví aspoň, že to neodešlo. */
    private const array UNKNOWN = ['teď mu napsat nešlo. Napiš nebo zavolej, ať to ví.', 'teď mu napsat nešlo. Napište nebo zavolejte, ať to ví.'];

    public function __construct(private NoticeOnce $notices, private AssistantPersonas $personas, private CustomerFollowUp $followUps) {}

    /**
     * Řekne řemeslníkovi do místnosti `$roomId`, že odpověď na kartu `$proposal` nepředala kvůli `$obstacle`.
     *
     * @param  list<string>  $writers  kdo ji nedostal, když k věci psala kontaktní osoba ({@see CustomerFollowUp::writerNames()}); jinak zákazník
     */
    public function tell(string $companyId, Proposal $proposal, string $roomId, string $obstacle, array $writers): void
    {
        $this->notices->raise($companyId, RoomSubject::NAME, $roomId, "proposal:{$proposal->id}:answer_not_relayed", About::always(AlwaysAlert::UnfinishedTask), fn (): string => $this->text($proposal, $obstacle, $writers, $this->personas->of($companyId)->tradesmanAddress));
    }

    /** @param  list<string>  $writers */
    private function text(Proposal $proposal, string $obstacle, array $writers, TradesmanAddress $address): string
    {
        $who = $writers === [] ? $this->followUps->customerName($proposal) ?? 'Zákazník' : implode(' ani ', $writers);

        return $address->pick(...self::ANSWER)." odpověď „{$proposal->answerWords()}“ se mi nepodařilo předat. {$who} se to ode mě nedozví: ".$address->pick(...(self::WHY[$obstacle] ?? self::UNKNOWN));
    }
}
