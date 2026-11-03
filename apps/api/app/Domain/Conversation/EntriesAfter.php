<?php

namespace App\Domain\Conversation;

/** Záznamy rozhovoru po kurzoru `seq`, od nejstaršího. */
final readonly class EntriesAfter
{
    /** @param  list<ConversationEntry>  $entries */
    public function __construct(public array $entries) {}
}
