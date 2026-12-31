<?php

namespace App\Domain\Scheduling\Activities;

use App\Support\Time\LocalDate;
use Carbon\CarbonImmutable;

/**
 * Příští běh činnosti: za které období je (jeho den, u měsíce první den) a od kdy smí běžet. `$ref` je značka modulu, když
 * období běh neurčí samo (ranní a večerní porada téhož dne); do plánu se nezapisuje.
 */
final readonly class PlannedRun
{
    public function __construct(public LocalDate $for, public CarbonImmutable $at, public ?string $ref = null) {}
}
