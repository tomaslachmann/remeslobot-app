<?php

namespace App\Domain\Drawer\Entry;

use App\Domain\Conversation\Days\FoldedDay;
use App\Support\Time\LocalDate;

/**
 * Den na vstupu do šuplíku (návrh 10a): složený den rozhovoru (CONTEXT: Složený den) s řádkem
 * pro řemeslníka. Dnešek firmy se jmenuje „Dnes“ („Dnes · 11 věcí“), ostatní dny dnem v týdnu
 * („středa · 9 věcí“); skloňování počtu má {@see FoldedDay}.
 */
final readonly class RecentDay
{
    private const string TODAY = 'Dnes';

    private function __construct(
        public LocalDate $date,
        public int $things,
        public string $line,
    ) {}

    public static function of(FoldedDay $day, LocalDate $today): self
    {
        return new self($day->date, $day->things, $day->date->compare($today) === 0 ? $day->lineNamed(self::TODAY) : $day->line());
    }
}
