<?php

namespace App\Domain\Scheduling\Activities;

use App\Support\Time\LocalDate;
use Carbon\CarbonImmutable;

/** Příští běh činnosti: za které období je (jeho den, u měsíce první den) a od kdy smí běžet. */
final readonly class PlannedRun
{
    public function __construct(public LocalDate $for, public CarbonImmutable $at) {}
}
