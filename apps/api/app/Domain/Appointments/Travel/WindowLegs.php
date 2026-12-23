<?php

namespace App\Domain\Appointments\Travel;

use App\Support\Time\TimeRange;

/**
 * Volné okno a termíny téhož dne, mezi kterými leží: odkud do něj člen jede a kam z něj. Na straně
 * bez termínu jede z výchozího místa nebo se do něj vrací: `$day` je úsek od začátku prvního volného
 * okna toho dne po konec posledního, tedy nejdřív, kdy z výchozího místa vyjíždí, a nejpozději, kdy
 * je zpět.
 */
final readonly class WindowLegs
{
    public function __construct(
        public TimeRange $window,
        public ?TravelNeighbour $before,
        public ?TravelNeighbour $after,
        public TimeRange $day,
    ) {}
}
