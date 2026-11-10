<?php

namespace App\Domain\Drawer\Sections\PriceList;

use App\Domain\Drawer\Sections\Section;

/** Přihrádka Ceník (vize 5.7): položky, ze kterých parťák počítá. Obsah čte #294. */
final class PriceListSection implements Section
{
    public function name(): string
    {
        return 'price_list';
    }
}
