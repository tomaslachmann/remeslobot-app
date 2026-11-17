<?php

namespace App\Domain\Assistant\Skips\CustomerStarted;

use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Sources\TurnSources;

/**
 * Tahy, které spustil zákazník (K10, #235, #1121): režimy, ve kterých parťák mluví se zákazníkem (`customer`, `phone`),
 * bez navazujících tahů ({@see TurnSources::followingUp()}), které nesou slova řemeslníka a spustil je řemeslník.
 * Jediná definice pro pojistky, které se jich týkají (denní strop tahů, úsporný režim).
 */
final readonly class CustomerStartedTurns
{
    /** Režimy, ve kterých parťák mluví se zákazníkem. */
    private const array MODES = [AssistantMode::Customer, AssistantMode::Phone];

    public function __construct(private TurnSources $sources) {}

    /** Spustil tah `$turn` zákazník? */
    public function covers(AssistantTurn $turn): bool
    {
        return in_array($turn->mode, self::MODES, true) && ! in_array($turn->trigger, $this->sources->followingUp(), true);
    }

    /**
     * Hodnoty `assistant_turns.mode` tahů se zákazníkem, pro dotaz nad tahy.
     *
     * @return list<string>
     */
    public function modes(): array
    {
        return array_map(fn (AssistantMode $mode): string => $mode->value, self::MODES);
    }

    /**
     * Podněty navazujících tahů, které se nepočítají, pro dotaz nad tahy.
     *
     * @return list<string>
     */
    public function followingUp(): array
    {
        return $this->sources->followingUp();
    }
}
