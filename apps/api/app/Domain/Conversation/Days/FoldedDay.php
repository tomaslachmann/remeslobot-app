<?php

namespace App\Domain\Conversation\Days;

use App\Domain\Conversation\Things\Things;
use App\Support\Time\LocalDate;
use App\Support\Time\SpokenTime;
use Carbon\CarbonImmutable;

/**
 * Den rozhovoru složený do jednoho řádku (CONTEXT: Složený den, vize 5.5): den v týdnu a počet
 * věcí ({@see Things}), třeba „středa · 9 věcí“. Celý den se dál čte jako stránka podle data.
 * Den může nést jiný název než den v týdnu ({@see named()}), třeba „Dnes“ na vstupu do šuplíku (#287).
 */
final readonly class FoldedDay
{
    private const string TODAY = 'Dnes';

    public function __construct(
        public LocalDate $date,
        public int $things,
        public ?string $name = null,
    ) {}

    /** Tentýž den se jménem místo dne v týdnu: „Dnes · 11 věcí“. */
    public function named(string $name): self
    {
        return new self($this->date, $this->things, $name);
    }

    /** Tentýž den, který se jmenuje „Dnes“, když je dnešek firmy `$today`; jinak beze změny. */
    public function namedWhenToday(LocalDate $today): self
    {
        return $this->date->compare($today) === 0 ? $this->named(self::TODAY) : $this;
    }

    /** Řádek pro řemeslníka: „středa · 9 věcí“. Den v týdnu plyne z kalendáře, ne z pásma. */
    public function line(): string
    {
        $day = $this->name ?? SpokenTime::weekday(CarbonImmutable::parse((string) $this->date, 'UTC'));

        return $day.' · '.trans_choice(':count věc|:count věci|:count věcí', $this->things, [], 'cs');
    }
}
