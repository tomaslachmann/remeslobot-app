<?php

namespace App\Domain\Assistant\Tools\Outcome;

use App\Domain\Rooms\InitiatedBy;

/** Kam řemeslník posílá vlastní zprávu a co má model dostat při odmítnutí odeslání. */
final readonly class ReplyDestination
{
    public function __construct(
        public string $room,
        public InitiatedBy $origin,
        public string $notSent,
    ) {}
}
