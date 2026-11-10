<?php

namespace App\Domain\Drawer\Sections\PriceList;

use App\Domain\Actions\Actor;
use App\Domain\Drawer\Sections\Section;

/** Přihrádka Ceník (vize 5.7): položky, ze kterých parťák počítá. Obsah čte #294. */
final class PriceListSection implements Section
{
    public function name(): string
    {
        return 'price_list';
    }

    /** TODO(#294): údaj na dlaždici přijde s obsahem přihrádky. */
    public function count(Actor $actor): ?int
    {
        return null;
    }
}
