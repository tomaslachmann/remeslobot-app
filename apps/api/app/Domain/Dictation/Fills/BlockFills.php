<?php

namespace App\Domain\Dictation\Fills;

use App\Domain\Crystallization\Block;
use App\Domain\Crystallization\Sentences\SentenceKinds;
use App\Domain\Crystallization\Sentences\SentenceSlots;
use App\Domain\Dictation\Fills\Job\JobFill;
use LogicException;

/**
 * Sloty kódu bloku po domluvení (#1163): po konci diktátu a po každé odpovědi na otázku vyplní
 * každý slot kódu druhu věty bloku ({@see SentenceSlots::$codeFields}) jeho modul ({@see SlotFill}).
 * Po odpovědi proto, že ta může změnit údaj, ze kterého slot vychází (komu). Model se nevolá.
 */
final readonly class BlockFills
{
    /** @var array<string, SlotFill> */
    private array $fills;

    public function __construct(private SentenceKinds $kinds, JobFill $job)
    {
        $this->fills = [$job->slot() => $job];
    }

    public function of(string $companyId, Block $block): Block
    {
        if ($block->sentenceKind === null) {
            return $block;
        }

        foreach (array_keys($this->kinds->get($block->sentenceKind)->slots()->codeFields) as $slot) {
            $fill = $this->fills[$slot] ?? throw new LogicException("Slot kódu {$slot} nemá modul, který ho vyplní.");
            $block = $fill->fill($companyId, $block);
        }

        return $block;
    }
}
