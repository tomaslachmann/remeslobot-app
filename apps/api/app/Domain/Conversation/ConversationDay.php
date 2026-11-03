<?php

namespace App\Domain\Conversation;

use App\Support\Time\LocalDate;

/** Jeden den rozhovoru (den je stránka): den firmy a jeho záznamy v pořadí rozhovoru. */
final readonly class ConversationDay
{
    /** @param  list<ConversationEntry>  $entries */
    public function __construct(
        public LocalDate $date,
        public array $entries,
    ) {}
}
