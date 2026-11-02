<?php

namespace App\Domain\Calendar;

use App\Support\Time\LocalDate;
use InvalidArgumentException;

/** Celodenní nepřítomnost [první den, den návratu), v pásmu firmy. */
final readonly class Absence
{
    public function __construct(public LocalDate $firstDay, public LocalDate $returnDate, public bool $active)
    {
        if ($firstDay->compare($returnDate) >= 0) {
            throw new InvalidArgumentException('Den návratu musí být po začátku nepřítomnosti.');
        }
    }

    public function includes(LocalDate $day): bool
    {
        return $this->active && $day->compare($this->firstDay) >= 0 && $day->compare($this->returnDate) < 0;
    }
}
