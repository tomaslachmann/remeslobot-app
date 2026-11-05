<?php

namespace App\Domain\Dictation\Questions;

use App\Domain\Crystallization\Block;
use App\Domain\Crystallization\Rows\RowSlot;
use App\Domain\Crystallization\Sentences\SentenceSlots;

/**
 * Jméno slotu v otázce řemeslníkovi ({@see SentenceSlots::label()}). Slot v řádku řekne i řádek,
 * aby se dva řádky daly rozlišit: podle toho, jak řemeslník položku řádku řekl (strukturované
 * pole `said_name` hodnoty, ne text přepisu), jinak podle pořadí řádku.
 */
final class SlotNames
{
    /** Slot v řádku s řečenou položkou: „množství u položky vinyl“. */
    public const string IN_NAMED_ROW = '%s u položky %s';

    /** Slot v řádku bez řečené položky: „množství na 2. řádku“. */
    public const string IN_ROW = '%s na %d. řádku';

    /** Pole hodnoty s tím, jak řemeslník položku řekl (položka ceníku i mimo něj). */
    private const string SAID_NAME = 'said_name';

    public static function of(SentenceSlots $slots, Block $block, string $key): string
    {
        $label = (string) $slots->label($key);
        $rowId = RowSlot::rowId($key);

        if ($rowId === null) {
            return $label;
        }
        $name = self::rowName($block, $rowId, $key);
        $position = array_search($rowId, $block->rows(), true);

        return match (true) {
            $name !== null => sprintf(self::IN_NAMED_ROW, $label, $name),
            $position !== false => sprintf(self::IN_ROW, $label, $position + 1),
            default => $label,
        };
    }

    /** Jak řemeslník řekl položku řádku `$rowId` (z jiného slotu řádku než `$except`); `null`, když neřekl. */
    private static function rowName(Block $block, string $rowId, string $except): ?string
    {
        foreach ($block->slots() as $slot) {
            $said = $slot->value?->data[self::SAID_NAME] ?? null;

            if ($slot->key !== $except && RowSlot::rowId($slot->key) === $rowId && is_string($said) && $said !== '') {
                return $said;
            }
        }

        return null;
    }
}
