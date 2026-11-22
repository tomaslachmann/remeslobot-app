<?php

namespace App\Domain\Calendar;

use App\Support\Time\TimeRange;

/**
 * Jakou část pracovního dne volné okno zabírá (#602): podle toho aplikace okno pojmenuje („Celý den“,
 * „Od 11:00“) z dat, bez čtení textu. Počítá se z pracovních úseků dne ({@see Availability::workingRanges()}).
 */
enum WindowExtent: string
{
    /** Od začátku do konce pracovní doby dne. */
    case WholeDay = 'whole_day';

    /** Začíná později a trvá do konce pracovní doby. */
    case UntilEnd = 'until_end';

    /** Od začátku pracovní doby, končí dřív. */
    case FromStart = 'from_start';

    /** Začíná později a končí dřív. */
    case Part = 'part';

    /**
     * @param  list<TimeRange>  $workingRanges  pracovní úseky dne, ve kterém okno leží, od prvního
     */
    public static function of(TimeRange $window, array $workingRanges): self
    {
        if ($workingRanges === []) {
            return self::Part;
        }
        $fromStart = $window->start->equalTo($workingRanges[0]->start);
        $untilEnd = $window->end->equalTo($workingRanges[count($workingRanges) - 1]->end);

        return match (true) {
            $fromStart && $untilEnd => self::WholeDay,
            $untilEnd => self::UntilEnd,
            $fromStart => self::FromStart,
            default => self::Part,
        };
    }
}
