<?php

namespace App\Domain\Assistant\FollowUp;

use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\FallbackReason;
use App\Domain\Assistant\Internal\TurnFollowUps;
use App\Domain\Assistant\TurnHandoff;
use App\Domain\Rooms\Outbound\CustomerOutbox;

/**
 * Odpověď navazujícího tahu se zákazníkovi nedostala, protože se stáhla při vrácení přiřazení (#731; rozhodnutí
 * manažera, review #737 kolo 2): Bára řemeslníkovi slíbila, že to předá, tak dostane předání
 * s `customer_notified: false`. Nový tah se neplánuje, psal by do vrácené místnosti s cizím kontextem.
 * Předání patří do místnosti, kam se rozhovor vrátil, a pod klíčem tahu vznikne jednou.
 *
 * TODO(#733): totéž pro navazující tah, který zastaví vrácení přiřazení ještě za běhu.
 */
final readonly class UndeliveredFollowUps
{
    public function __construct(
        private TurnFollowUps $followUps,
        private TurnHandoff $handoff,
        private CustomerOutbox $outbox,
    ) {}

    /** @param  list<string>  $inputIds  vstupy, jejichž odpověď se zastavila */
    public function handOver(string $companyId, AssistantMode $mode, string $roomId, array $inputIds): void
    {
        foreach ($this->followUps->answering($companyId, $mode, $inputIds) as $turn) {
            if ($this->outbox->withdrawnSince($turn->lastInputId, $turn->id)) {
                $this->handoff->lastResort($turn->movedTo($roomId), FallbackReason::NoCustomerReply);
            }
        }
    }
}
