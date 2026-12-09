<?php

namespace App\Domain\Assistant\Modes\Tradesman\Totals;

use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Internal\TurnJournal;
use App\Domain\Assistant\Outgoing\TradesmanAnswer\TradesmanAnswerChannel;
use App\Domain\Assistant\Tools\Calculate\CalculateTool;
use App\Domain\Assistant\Tools\GetTotal\GetTotalTool;

/**
 * Tah, který sečetl peníze ({@see GetTotalTool}, #923, nebo je spočítal kalkulačkou, #1890): odpověď řemeslníkovi nejde proudem a bez přemýšlení,
 * až po kontrole částek ({@see TradesmanAnswerChannel}). Rozhoduje, co se v tahu stalo, ne číslice v textu (ADR 0041).
 */
final readonly class TotalsCheck
{
    /** Nástroje, po kterých tah řekne částku, kterou spočítal kód: sečtené záznamy a kalkulačka (#1890). */
    public const array TOOLS = [GetTotalTool::NAME, CalculateTool::NAME];

    public function __construct(private TurnJournal $journal) {}

    /** Sečetl tah peníze? Pak odpověď nejde řemeslníkovi bez kontroly a přemýšlení vůbec. */
    public function summed(AssistantTurn $turn): bool
    {
        $steps = $this->journal->steps($turn);

        return array_any(self::TOOLS, fn (string $tool): bool => $steps->succeeded($tool));
    }
}
