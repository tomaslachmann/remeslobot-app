<?php

namespace App\Domain\Conversation\Days;

use App\Domain\Conversation\Things\Things;
use App\Support\Time\LocalDate;
use App\Support\Time\SpokenTime;
use Carbon\CarbonImmutable;

/**
 * Den rozhovoru složený do jednoho řádku (CONTEXT: Složený den, vize 5.5): den v týdnu a počet
 * věcí ({@see Things}), třeba „středa · 9 věcí“. Celý den se dál čte jako stránka podle data.
 */
final readonly class FoldedDay
{
    public function __construct(
        public LocalDate $date,
        public int $things,
    ) {}

    /** Řádek pro řemeslníka: „středa · 9 věcí“. Den v týdnu plyne z kalendáře, ne z pásma. */
    public function line(): string
    {
        $weekday = SpokenTime::weekday(CarbonImmutable::parse((string) $this->date, 'UTC'));

        return $weekday.' · '.trans_choice(':count věc|:count věci|:count věcí', $this->things, [], 'cs');
    }
}
