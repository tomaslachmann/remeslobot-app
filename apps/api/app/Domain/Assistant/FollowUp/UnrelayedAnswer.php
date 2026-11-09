<?php

namespace App\Domain\Assistant\FollowUp;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Company\Persona\AssistantPersonas;
use App\Domain\Company\Persona\TradesmanAddress;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Subjects\Room\RoomSubject;
use App\Domain\Proposals\Types\Notice\NoticeType;
use Illuminate\Support\Facades\Log;

/**
 * Řemeslník ťukl na odpověď, kterou Bára zákazníkovi předat nemůže, a ona mu řekne proč (#810): zprávou
 * řemeslníkovi (`notice`), stejně jako u termínu, který zákazník nedostal (#673). Po ťuknutí žádný její tah
 * neběží, takže to řekne zpráva. Jedna na kartu, i když se událost zpracuje znovu.
 */
final readonly class UnrelayedAnswer
{
    private const array ANSWER = ['Tvoji', 'Vaši'];

    /** Proč to nešlo a co dál, podle překážky ({@see CustomerFollowUp::obstacle()}). */
    private const array WHY = [
        CustomerFollowUp::SILENT => ['máš nastavené, že tomuhle zákazníkovi píšeš jen ty. Napiš nebo zavolej, ať to ví.', 'máte nastavené, že tomuhle zákazníkovi píšete jen vy. Napište nebo zavolejte, ať to ví.'],
        CustomerFollowUp::NO_PERSON => ['nevím, kdo v téhle místnosti je, takže mu nemám jak napsat. Jestli na něj máš kontakt, ozvi se mu.', 'nevím, kdo v téhle místnosti je, takže mu nemám jak napsat. Jestli na něj máte kontakt, ozvěte se mu.'],
        CustomerFollowUp::NO_INPUT => ['zprávu, na kterou jsem chtěla odpovědět, už nemám. Napiš nebo zavolej, ať to ví.', 'zprávu, na kterou jsem chtěla odpovědět, už nemám. Napište nebo zavolejte, ať to ví.'],
    ];

    /** Překážka, kterou věty výše neznají: řemeslník se dozví aspoň, že to neodešlo. */
    private const array UNKNOWN = ['teď mu napsat nešlo. Napiš nebo zavolej, ať to ví.', 'teď mu napsat nešlo. Napište nebo zavolejte, ať to ví.'];

    public function __construct(private Actions $actions, private AssistantPersonas $personas, private CustomerFollowUp $followUps) {}

    /** Řekne řemeslníkovi do místnosti `$roomId`, že odpověď na kartu `$proposal` zákazníkovi nepředala kvůli `$obstacle`. */
    public function tell(string $companyId, Proposal $proposal, string $roomId, string $obstacle): void
    {
        $actor = Actor::system($companyId);
        $key = "proposal:{$proposal->id}:answer_not_relayed";

        // Text je z dnešního jména a persony: stejný klíč s jiným textem by byl konflikt a zasekl konzumenta.
        if ($this->actions->completed($actor, RaiseProposal::class, $key) !== null) {
            return;
        }
        $text = $this->text($proposal, $obstacle, $this->personas->of($companyId)->tradesmanAddress);

        // TODO(#296): jméno v textu návrhu i ve vstupu `RaiseProposal` smaže až redakce při výmazu člověka (ADR 0040).
        $result = $this->actions->run($actor, new RaiseProposal(NoticeType::NAME, RoomSubject::NAME, $roomId, ['text' => $text], $key), $key);

        // Odmítnutí je deterministické a opakování by ho nezměnilo: konzument firmy nesmí stát kvůli jedné zprávě.
        if (! $result->ok()) {
            Log::warning('Řemeslníkovi nejde říct, že odpověď z karty neodešla.', ['proposal_id' => $proposal->id, 'code' => $result->data['code'] ?? null]);
        }
    }

    private function text(Proposal $proposal, string $obstacle, TradesmanAddress $address): string
    {
        $who = $this->followUps->customerName($proposal) ?? 'Zákazník';

        return $address->pick(...self::ANSWER)." odpověď „{$proposal->answerWords()}“ jsem nepředala. {$who} se to ode mě nedozví: ".$address->pick(...(self::WHY[$obstacle] ?? self::UNKNOWN));
    }
}
