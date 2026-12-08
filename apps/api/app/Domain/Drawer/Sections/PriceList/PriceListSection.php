<?php

namespace App\Domain\Drawer\Sections\PriceList;

use App\Domain\Actions\Actor;
use App\Domain\Drawer\Records\PriceList\PriceListRecordKind;
use App\Domain\Drawer\Sections\RecordCount;
use App\Domain\Drawer\Sections\Section;

/**
 * Přihrádka Ceník (vize 5.7): položky, ze kterých parťák počítá. Obsah čte aplikace z druhu
 * záznamu `price_list` (#294); na dlaždici je počet všech položek (návrh 10b: „14 položek“),
 * potvrzených i čekajících na potvrzení,
 * bez vyřazených (#525).
 */
final readonly class PriceListSection implements Section
{
    public function __construct(private RecordCount $records) {}

    public function name(): string
    {
        return 'price_list';
    }

    public function count(Actor $actor): int
    {
        return $this->records->of(PriceListRecordKind::NAME, [], $actor);
    }
}
