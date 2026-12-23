<?php

namespace App\Domain\Appointments\Travel;

use App\Support\Time\TimeRange;

/** Volný čas, který člen stihne ({@see ReachableTimes::first()}), a otisk cesty, se kterou se počítal. */
final readonly class ReachableTime
{
    /** @param  string|null  $basis  z čeho je spočítaná cesta ({@see WindowLegs::basis()}); `null` = místo se nezná, čas je jen podle kalendáře */
    public function __construct(public TimeRange $during, public ?string $basis) {}
}
