<?php

namespace App\Domain\Appointments\Travel;

use App\Support\Time\TimeRange;

/**
 * Volné okno po započtení dojezdů a minuty jízdy bez provozu od termínu před oknem k zákazníkovi
 * a od zákazníka k termínu po okně, aby si rezervu mohla určit Bára (ADR 0046). Okno nemusí být
 * o celé ty minuty kratší: mezi termínem a oknem může ležet jiné obsazení. Strana bez sousedního
 * termínu nese místo toho minuty z výchozího místa člena k zákazníkovi nebo od zákazníka zpět,
 * když výchozí místo má polohu. Strana, kterou nebylo z čeho počítat (neznámý cíl, výchozí místo
 * bez polohy), v `$drive` není; `null` znamená, že počítat bylo z čeho, ale dojezd se zjistit nepodařilo.
 */
final readonly class TravelledWindow
{
    public const string FROM_PREVIOUS = 'from_previous';

    public const string TO_NEXT = 'to_next';

    public const string FROM_HOME = 'from_home';

    public const string TO_HOME = 'to_home';

    /** @param  array<self::FROM_PREVIOUS|self::TO_NEXT|self::FROM_HOME|self::TO_HOME, int|null>  $drive */
    public function __construct(public TimeRange $during, public array $drive = []) {}
}
