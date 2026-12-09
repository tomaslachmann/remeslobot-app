<?php

namespace App\Domain\Assistant\Modes\Tradesman\QuickReplies;

use App\Domain\Assistant\Modes\Tradesman\Thinking\TurnThinking;
use App\Domain\Assistant\Modes\Tradesman\Totals\TotalsCheck;
use App\Domain\Assistant\TurnEnd;
use App\Domain\Conversation\Kinds\EntryThinking;
use App\Domain\Conversation\Kinds\QuickReplies;

/**
 * Obsah závěrečné odpovědi parťáka v rozhovoru: text, přemýšlení (#705) a rychlé odpovědi (#1816). Tah, který sečetl
 * peníze, nemá ani jedno z nich (mohla by v nich být částka, kterou kontrola částek nevidí, {@see TotalsCheck}), a odpověď,
 * kterou kontrola odchozího textu nahradila jinou větou, rychlé odpovědi taky ztrácí: patřily k původní otázce.
 */
final readonly class AnswerBody
{
    public function __construct(private TotalsCheck $totals, private TurnThinking $thinking, private TurnQuickReplies $quickReplies) {}

    /** @return array<string, mixed> */
    public function of(TurnEnd $end, string $text): array
    {
        $turn = $end->turn;
        $summed = $this->totals->summed($turn);
        $thinking = $summed ? null : $this->thinking->of($turn);
        $replies = $summed || $text !== trim($end->reply->text()) ? null : $this->quickReplies->of($turn);

        return ['text' => $text]
            + ($thinking === null ? [] : [EntryThinking::FIELD => $thinking->body()])
            + ($replies === null ? [] : [QuickReplies::FIELD => $replies]);
    }
}
