<?php

namespace Tests\Support\Pdf;

use Closure;

/** Hledání hranice strany (#1450): nejmenší počet položek, kdy PDF přejde na druhou stranu. */
final class PageOverflow
{
    /** @param  Closure(int): string  $pdf  PDF s daným počtem položek */
    public static function first(Closure $pdf, int $max = 40): int
    {
        [$low, $high] = [1, $max];
        while ($low < $high) {
            $middle = intdiv($low + $high, 2);
            [$low, $high] = Poppler::pages($pdf($middle)) > 1 ? [$low, $middle] : [$middle + 1, $high];
        }

        return $low;
    }
}
