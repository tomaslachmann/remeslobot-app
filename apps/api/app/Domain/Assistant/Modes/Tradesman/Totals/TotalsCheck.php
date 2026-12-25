<?php

namespace App\Domain\Assistant\Modes\Tradesman\Totals;

use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Internal\TurnJournal;
use App\Domain\Assistant\Internal\TurnSteps;
use App\Domain\Assistant\Outgoing\TradesmanAnswer\TradesmanAnswerChannel;
use App\Domain\Assistant\Tools\SumsMoney;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Assistant\Tools\TurnTools;
use Illuminate\Contracts\Container\Container;

/**
 * Tah, který sečetl nebo spočítal peníze (nástroj {@see SumsMoney}: `get_total` #923, `calculate` #1890): odpověď
 * řemeslníkovi nejde proudem a bez přemýšlení, až po kontrole částek ({@see TradesmanAnswerChannel}). Rozhoduje,
 * co se v tahu stalo, ne číslice v textu (ADR 0041).
 */
final readonly class TotalsCheck
{
    public function __construct(private TurnJournal $journal, private Container $container) {}

    /**
     * Jména nástrojů režimu řemeslníka, po kterých tah řekne částku, kterou spočítal kód.
     *
     * Registr nástrojů se bere až při použití: nástroje se skládají z modulů, které režim a tuhle kontrolu samy potřebují.
     *
     * @return list<string>
     */
    public function tools(): array
    {
        return array_values(array_map(fn (TurnTool $tool): string => $tool->name(), array_filter($this->container->make(TurnTools::class)->forMode(AssistantMode::Tradesman), fn (TurnTool $tool): bool => $tool instanceof SumsMoney)));
    }

    /** Sečetl tah peníze? Pak odpověď nejde řemeslníkovi bez kontroly a přemýšlení vůbec. */
    public function summed(AssistantTurn $turn): bool
    {
        return $this->summedIn($this->journal->steps($turn));
    }

    public function summedIn(TurnSteps $steps): bool
    {
        return array_any($this->tools(), fn (string $tool): bool => $steps->succeeded($tool));
    }
}
