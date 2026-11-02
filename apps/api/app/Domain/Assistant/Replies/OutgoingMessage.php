<?php

namespace App\Domain\Assistant\Replies;

use App\Domain\Rooms\InitiatedBy;

/**
 * Zpráva zákazníkovi, kterou tah předává modulu odchozích zpráv (#36): do místnosti, kanálem,
 * kterým zákazník psal naposledy, s původem podle návrhu §1.4.
 */
final readonly class OutgoingMessage
{
    public function __construct(
        public string $roomId,
        public string $channel,
        public string $body,
        public InitiatedBy $initiatedBy,
    ) {}
}
