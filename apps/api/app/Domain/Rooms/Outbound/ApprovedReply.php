<?php

namespace App\Domain\Rooms\Outbound;

/**
 * Odpověď zákazníkovi v tvaru `reply_customer` (tvrzení, #104), kterou schválil řemeslník
 * návrhem (#31). Tvrzení rozloží na text až odchozí zprávy (#36) v okamžiku odeslání.
 */
final readonly class ApprovedReply
{
    /**
     * @param  array<string, mixed>  $reply  odpověď v tvaru `reply_customer`, beze změny
     */
    public function __construct(
        public string $proposalId,
        public array $reply,
        public string $approvedBy,
    ) {}
}
