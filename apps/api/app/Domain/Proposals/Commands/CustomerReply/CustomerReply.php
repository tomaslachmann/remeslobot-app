<?php

namespace App\Domain\Proposals\Commands\CustomerReply;

use App\Domain\Rooms\InitiatedBy;

/**
 * Schválená odpověď zákazníkovi, jak ji exekutor předá odchozí zprávě (#36). Původ
 * `initiatedBy` je ten, který určil vznik návrhu; schválení ho nemění, takže zpráva
 * Hlídače dál podléhá tichým hodinám a stropu (ADR 0041). Odesílá parťák, `approvedBy`
 * je řemeslník, který odpověď schválil.
 */
final readonly class CustomerReply
{
    /**
     * @param  array<string, mixed>  $reply  odpověď v tvaru `reply_customer` (tvrzení, #104), beze změny
     */
    public function __construct(
        public string $proposalId,
        public string $roomId,
        public array $reply,
        public InitiatedBy $initiatedBy,
        public string $approvedBy,
    ) {}
}
