<?php

namespace App\Domain\Assistant\Subjects\CompanionNotices;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Events\Consumer;
use App\Domain\Events\StartFrom;
use App\Domain\Events\StoredEvent;
use App\Domain\Proposals\Actions\WithdrawProposal;
use App\Domain\Proposals\Events\ProposalWithdrawn;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\TurnOrigins;
use App\Domain\Proposals\Types\DecisionCardType;
use App\Domain\Proposals\Types\InformsOnly;
use App\Domain\Proposals\Types\ProposalTypes;

/**
 * Stažená karta bere s sebou oznámení, kterým ji myšlení provázelo (živá zkouška #2074): Hlídač ke kartě často řekne
 * řemeslníkovi „čeká na kartě“ (`notify_tradesman` v témž tahu). Když se karta stáhne (jakýmkoli stažením: změna faktury,
 * úprava na kartě, ztráta smyslu), oznámení by dál tvrdilo, že karta čeká, a další probuzení by kvůli němu mlčelo.
 * Provázející oznámení je oznámení ({@see InformsOnly}) téhož myšlení ({@see TurnOrigins::fromThinking()}) nad týmž
 * subjektem, které ještě nikdo nevzal na vědomí; stáhne se stejnou akcí jako karta. Oznámení z tahu zákazníka nebo
 * řemeslníka (karta poptávky, domluvený termín) říká, co se stalo, a zůstává. Kód text oznámení nečte.
 *
 * Konzument logu: stažení má klíč události a oznámení, opakování nic nezdvojí.
 */
final readonly class WithdrawCompanionNotices implements Consumer
{
    public function __construct(private Actions $actions, private ProposalTypes $types, private TurnOrigins $origins) {}

    public function name(): string
    {
        return 'assistant.withdraw_companion_notices';
    }

    public function startsAt(): StartFrom
    {
        return StartFrom::Now;
    }

    public function handle(StoredEvent $event): void
    {
        $card = $event->is(ProposalWithdrawn::class) ? Proposal::query()->find($event->aggregateId) : null;
        if ($card?->turn_id === null || ! $this->types->find($card->type) instanceof DecisionCardType || ! $this->origins->fromThinking($card->turn_id)) {
            return;
        }
        $notices = Proposal::query()->where('turn_id', $card->turn_id)->where('status', ProposalStatus::Pending)
            ->where('subject_type', $card->subject_type)->where('subject_id', $card->subject_id)
            ->orderBy('created_at')->orderBy('id')->get();
        foreach ($notices as $notice) {
            $type = $this->types->find($notice->type);
            if ($type instanceof InformsOnly && $type->informs($notice)) {
                $this->actions->run(Actor::assistant($event->companyId), new WithdrawProposal($notice->id), "proposal.withdrawn:{$event->id}:companion:{$notice->id}");
            }
        }
    }
}
