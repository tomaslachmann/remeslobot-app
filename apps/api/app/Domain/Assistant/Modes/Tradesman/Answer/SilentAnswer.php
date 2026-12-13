<?php

namespace App\Domain\Assistant\Modes\Tradesman\Answer;

use App\Domain\Assistant\Internal\TurnJournal;
use App\Domain\Assistant\Modes\Tradesman\ConversationDelivery;
use App\Domain\Assistant\TurnEnd;
use App\Domain\Conversation\Kinds\Block\BlockKind;

/**
 * Odpověď bez textu i bez volání, po které řemeslník z tahu nemá nic, ani blok z nástroje, ani kartu (#1712): ticho,
 * ne konec. Když blok nebo kartu dostal, stačí mu jako dnes.
 */
final readonly class SilentAnswer
{
    public function __construct(private ConversationDelivery $delivery, private TurnJournal $journal) {}

    /** `$text` je zobrazený text odpovědi ({@see AnswerBody::text()}). */
    public function is(TurnEnd $end, string $text): bool
    {
        return $text === '' && $end->reply->toolCalls() === [] && ! $this->delivery->delivered($end->turn, BlockKind::NAME)
            && $this->journal->steps($end->turn)->proposalActedOn() === null;
    }
}
