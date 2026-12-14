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

    /**
     * Den návratu z nepřítomnosti, která zahrnuje `$day`, i přes překrývající se a navazující nepřítomnosti
     * (nejpozdější návrat řetězu); `null` = v ten den je člen tu. Jediná definice pro kalendář i hlavičku rozhovoru.
     *
     * @param  list<Absence>  $absences
     */
    public static function returnFrom(array $absences, LocalDate $day): ?LocalDate
    {
        usort($absences, fn (self $a, self $b) => $a->firstDay->compare($b->firstDay));
        $return = null;
        foreach ($absences as $absence) {
            if ($absence->includes($return ?? $day)) {
                $return = $absence->returnDate;
            }
        }

        return $return;
    }
}
