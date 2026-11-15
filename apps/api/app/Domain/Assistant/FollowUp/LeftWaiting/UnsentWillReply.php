<?php

namespace App\Domain\Assistant\FollowUp\LeftWaiting;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\ConsumerActions;
use App\Domain\Assistant\FollowUp\CustomerFollowUp;
use App\Domain\Assistant\FollowUp\UnrelayedAnswer;
use App\Domain\Company\Persona\AssistantPersonas;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Subjects\Room\RoomSubject;
use App\Domain\Proposals\Types\Notice\NoticeType;

/**
 * Odchozí zprávy šablonu „ozve se vám sám“ odmítly hned při zařazení (řemeslník mezitím přepnul na „mluvím
 * jen já“, zákazník nemá kam psát, řemeslník Báře zahajování vypnul), a tak to Bára řekne řemeslníkovi zprávou (`notice`), stejně
 * jako odpověď z karty, kterou předat nešlo ({@see UnrelayedAnswer}). Zprávu, kterou zadrží nebo stáhne až
 * fronta, řeší otázky odchozích zpráv jako u každé zahajované zprávy (strop, „Poslat i tak?“). Jedna na
 * kartu, i když se událost zpracuje znovu.
 */
final readonly class UnsentWillReply
{
    private const array TEXT = [
        ' se ode mě nedozví, že se ozveš ty: zprávu teď poslat nešlo. Napiš nebo zavolej, ať to ví.',
        ' se ode mě nedozví, že se ozvete vy: zprávu teď poslat nešlo. Napište nebo zavolejte, ať to ví.',
    ];

    public function __construct(private Actions $actions, private ConsumerActions $consumerActions, private AssistantPersonas $personas, private CustomerFollowUp $followUps) {}

    /** Řekne řemeslníkovi do místnosti `$roomId`, že zákazník karty `$proposal` šablonu nedostal. */
    public function tell(string $companyId, Proposal $proposal, string $roomId): void
    {
        $actor = Actor::system($companyId);
        $key = "proposal:{$proposal->id}:will_reply_unsent";

        // Text je z dnešního jména a persony: stejný klíč s jiným textem by byl konflikt a zasekl konzumenta.
        if ($this->actions->completed($actor, RaiseProposal::class, $key) !== null) {
            return;
        }
        $who = $this->followUps->customerName($proposal) ?? 'Zákazník';
        $text = $who.$this->personas->of($companyId)->tradesmanAddress->pick(...self::TEXT);

        // TODO(#296): jméno v textu návrhu i ve vstupu `RaiseProposal` smaže až redakce při výmazu člověka (ADR 0040).
        $this->consumerActions->run($actor, new RaiseProposal(NoticeType::NAME, RoomSubject::NAME, $roomId, ['text' => $text], $key), $key);
    }
}
