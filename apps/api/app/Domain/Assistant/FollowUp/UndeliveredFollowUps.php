<?php

namespace App\Domain\Assistant\FollowUp;

use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\FallbackReason;
use App\Domain\Assistant\Internal\TurnFollowUps;
use App\Domain\Assistant\Sources\TurnSources;
use App\Domain\Assistant\TurnHandoff;
use App\Domain\Rooms\Outbound\CustomerOutbox;

/**
 * Bára řemeslníkovi slíbila, že to zákazníkovi předá, a vrácení přiřazení tomu zabránilo: odpověď navazujícího
 * tahu se stáhla, nebo se tah zastavil (#731; rozhodnutí manažera, review #737 kolo 2). Řemeslník dostane
 * předání s `customer_notified: false`. Nový tah se neplánuje, psal by do vrácené místnosti s cizím
 * kontextem. Předání patří do místnosti, kam se rozhovor vrátil, a pod klíčem tahu vznikne jednou.
 */
final readonly class UndeliveredFollowUps
{
    public function __construct(
        private TurnFollowUps $followUps,
        private TurnSources $sources,
        private TurnHandoff $handoff,
        private CustomerOutbox $outbox,
    ) {}

    /**
     * Stažené odpovědi navazujících tahů na vstupy `$inputIds`.
     *
     * @param  list<string>  $inputIds  vstupy, jejichž odpověď se zastavila
     */
    public function replyWithdrawn(string $companyId, AssistantMode $mode, string $roomId, array $inputIds): void
    {
        foreach ($this->followUps->answering($companyId, $mode, $inputIds) as $turn) {
            if ($this->outbox->withdrawnSince($turn->lastInput(), $turn->id)) {
                $this->handOver($turn, $roomId);
            }
        }
    }

    /** Vrácení přiřazení zastavilo tah `$turn`; když jen navazoval, řemeslník dostane předání do `$roomId`. */
    public function turnStopped(AssistantTurn $turn, string $roomId): void
    {
        if ($this->sources->of($turn)->followsUp()) {
            $this->handOver($turn, $roomId);
        }
    }

    /**
     * Řemeslník dostane předání tahu `$turn` do `$roomId`; předání z tahu samého už mu říká, že se zákazník nic nedozvěděl.
     * Volá ho i zpráva, která nesla odpověď za navazující tah a nedošla (`UndeliveredSkips`, #1993).
     */
    public function handOver(AssistantTurn $turn, string $roomId): void
    {
        if (! $this->handoff->exists($turn)) {
            $this->handoff->lastResort($turn->movedTo($roomId), FallbackReason::NoCustomerReply);
        }
    }
}
