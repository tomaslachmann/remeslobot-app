<?php

namespace App\Domain\Conversation\Changes;

use App\Domain\Conversation\Things;
use App\Support\Time\LocalDate;

/**
 * Co se v rozhovoru změnilo od Minule (CONTEXT: Minule, vize 5.1): kolik věcí přibylo po záznamu
 * `seenSeq` ({@see Things}) a kolik z nich jsou návrhy, které na řemeslníka ještě čekají.
 * `seenOn` je den firmy, kdy řemeslník rozhovor naposledy viděl.
 */
final readonly class ChangesSince
{
    public function __construct(
        public LocalDate $seenOn,
        public int $seenSeq,
        public int $things,
        public int $waiting,
    ) {}
}
