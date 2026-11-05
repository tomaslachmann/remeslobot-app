<?php

namespace App\Domain\Dictation\Questions;

use App\Domain\Crystallization\Block;
use App\Domain\Crystallization\Rows\RowSlot;
use App\Domain\Crystallization\Sentences\SentenceSlots;
use App\Domain\Crystallization\Values\ValueKinds;
use LogicException;

/**
 * Jména slotů v otázce řemeslníkovi ({@see SentenceSlots::label()}). Slot v řádku řekne i řádek,
 * aby se dva řádky daly rozlišit: podle toho, jak řemeslník položku řádku řekl (říká druh hodnoty,
 * {@see ValueKinds::rowName()}), jinak podle pořadí řádku. Pořadí platí i tehdy, když by dvě jména
 * vyšla stejně (dva řádky se stejnou položkou).
 */
final readonly class SlotNames
{
    /** Slot v řádku s řečenou položkou: „množství u položky vinyl“. */
    public const string IN_NAMED_ROW = '%s u položky %s';

    /** Slot v řádku bez řečené položky: „množství na 2. řádku“. */
    public const string IN_ROW = '%s na %d. řádku';

    public function __construct(private ValueKinds $values) {}

    /**
     * @param  non-empty-list<string>  $keys  sloty druhu věty, jejichž řádky blok má
     * @return non-empty-list<string> jména ve stejném pořadí
     */
    public function of(SentenceSlots $slots, Block $block, array $keys): array
    {
        $names = array_map(fn (string $key) => $this->named($slots, $block, $key), $keys);
        $counts = array_count_values($names);

        return array_map(
            fn (string $key, string $name) => $counts[$name] > 1 ? self::positioned($slots, $block, $key) : $name,
            $keys,
            $names,
        );
    }

    private function named(SentenceSlots $slots, Block $block, string $key): string
    {
        $rowName = $this->rowName($block, $key);

        return $rowName === null ? self::positioned($slots, $block, $key) : sprintf(self::IN_NAMED_ROW, (string) $slots->label($key), $rowName);
    }

    /** Jméno slotu s pořadím řádku; slot mimo řádky jen své jméno. */
    private static function positioned(SentenceSlots $slots, Block $block, string $key): string
    {
        $label = (string) $slots->label($key);
        $rowId = RowSlot::rowId($key);

        if ($rowId === null) {
            return $label;
        }
        $position = array_search($rowId, $block->rows(), true);

        if ($position === false) {
            throw new LogicException("Řádek {$rowId} v bloku není, otevřená oprava ho jmenovat nemá.");
        }

        return sprintf(self::IN_ROW, $label, $position + 1);
    }

    /** Jak řemeslník řekl položku řádku slotu `$key` (z jiného slotu řádku); `null`, když neřekl. */
    private function rowName(Block $block, string $key): ?string
    {
        $rowId = RowSlot::rowId($key);

        foreach ($block->slots() as $slot) {
            if ($rowId !== null && $slot->key !== $key && RowSlot::rowId($slot->key) === $rowId && $slot->value !== null) {
                $name = $this->values->rowName($slot->value);

                if ($name !== null) {
                    return $name;
                }
            }
        }

        return null;
    }
}
