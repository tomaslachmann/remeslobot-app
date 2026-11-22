<?php

namespace App\Domain\Appointments\Travel;

use App\Support\Time\TimeRange;

/**
 * Volné okno po započtení dojezdů a minuty jízdy bez provozu od termínu před oknem k zákazníkovi
 * a od zákazníka k termínu po okně, aby si rezervu mohla určit Bára (ADR 0046). Okno nemusí být
 * o celé ty minuty kratší: mezi termínem a oknem může ležet jiné obsazení. Strana bez sousedního
 * termínu nebo bez známého cíle v `$drive` není; `null` znamená, že termín na té straně je, ale
 * dojezd se zjistit nepodařilo.
 */
final readonly class TravelledWindow
{
    public const string FROM_PREVIOUS = 'from_previous';

    public const string TO_NEXT = 'to_next';

    /** @param  array<self::FROM_PREVIOUS|self::TO_NEXT, int|null>  $drive */
    public function __construct(public TimeRange $during, public array $drive = []) {}
}
