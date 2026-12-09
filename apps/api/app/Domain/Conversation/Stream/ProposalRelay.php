<?php

namespace App\Domain\Conversation\Stream;

use App\Domain\Company\Membership;
use App\Domain\Events\Consumer;
use App\Domain\Events\StartFrom;
use App\Domain\Events\StoredEvent;
use App\Domain\Proposals\Events\ProposalRaised;
use App\Domain\Proposals\Events\ProposalSignatureRequested;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Proposals;
use App\Domain\Proposals\Subjects\ProposalSubjects;

/**
 * Nový návrh mimo rozhovor (místnost, termín, soubor; #615) nemá záznam v rozhovoru, takže o něm
 * `entry_added` nic neřekne. Aktivní členové firmy, kteří takový návrh vidí ve výpisu
 * ({@see Proposals::open()}), dostanou zprávu `proposal_raised`, ať si výpis
 * obnoví. Návrh nad soukromým rozhovorem přejde: vidí ho jen vlastník a ten dostane `entry_added`.
 *
 * Běží mimo akci, která návrh založila, a předání gateway jde jobem po commitu
 * ({@see RelayStreamMessage}): nedrží transakci a návrh nemůže shodit. Členy čte v kontextu firmy
 * události. Pád mezi commitem a předáním zprávu ztratí (kurzor je už posunutý a job se neopakuje);
 * aplikace návrh najde při další obnově výpisu.
 *
 * Žádost o podpis karty ({@see ProposalSignatureRequested}, #1810) dostane jen ten, kdo o podpis žádá, zprávou
 * `signature_requested` s ID karty, stejnou cestou po commitu, a jen dokud žádost na kartě platí.
 *
 * TODO(#596): po zavedení rolí poslat zprávu jen členům, kteří návrh smí vidět.
 */
final readonly class ProposalRelay implements Consumer
{
    public function __construct(private ProposalSubjects $subjects) {}

    public function name(): string
    {
        return 'conversation.proposal_relay';
    }

    public function startsAt(): StartFrom
    {
        return StartFrom::Now;
    }

    public function handle(StoredEvent $event): void
    {
        if ($event->is(ProposalSignatureRequested::class)) {
            /** @var array{requested_by: string} $payload schéma typu události */
            $payload = $event->payload;
            // Jen žádost, která pořád platí a je jeho: karta mezitím vyřízená, změněná nebo s novější žádostí zprávu nepošle.
            $request = Proposal::query()->find($event->aggregateId)?->signatureRequest();
            if ($request !== null && $request['requested_by'] === $payload['requested_by']) {
                dispatch(new RelayStreamMessage($event->companyId, $payload['requested_by'], StreamMessage::signatureRequested($event->aggregateId)))->afterCommit();
            }

            return;
        }
        if (! $event->is(ProposalRaised::class)) {
            return;
        }
        $proposal = Proposal::query()->find($event->aggregateId);

        if ($proposal === null || $this->subjects->get($proposal->subject_type)->ownedBySubjectUser()) {
            return;
        }
        foreach (Membership::activeUserIds() as $userId) {
            dispatch(new RelayStreamMessage($event->companyId, $userId, StreamMessage::proposalRaised()))->afterCommit();
        }
    }
}
