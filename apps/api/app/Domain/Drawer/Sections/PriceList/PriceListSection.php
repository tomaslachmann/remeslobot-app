<?php

namespace App\Domain\Drawer\Sections\PriceList;

use App\Domain\Actions\Actor;
use App\Domain\Actions\Rejection;
use App\Domain\Drawer\Records\PriceList\PriceListRecordKind;
use App\Domain\Drawer\Records\RecordKinds;
use App\Domain\Drawer\Sections\Section;
use LogicException;

/**
 * Přihrádka Ceník (vize 5.7): položky, ze kterých parťák počítá. Obsah čte aplikace z druhu
 * záznamu `price_list` (#294); na dlaždici je počet všech položek (návrh 10b: „14 položek“),
 * potvrzených i čekajících na potvrzení.
 */
final readonly class PriceListSection implements Section
{
    public function __construct(private RecordKinds $kinds) {}

    public function name(): string
    {
        return 'price_list';
    }

    /** Počítá registr druhů, takže platí totéž co pro výpis: firma aktéra i pevná hranice druhu. */
    public function count(Actor $actor): int
    {
        try {
            return $this->kinds->list($this->kinds->query(PriceListRecordKind::NAME, limit: 1), $actor)->count;
        } catch (Rejection $rejection) {
            // Druh je z kódu, ne ze vstupu: odmítnutí tu je chyba, ne odpověď řemeslníkovi.
            throw new LogicException('Přihrádka Ceník nespočítala položky: '.$rejection->getMessage(), previous: $rejection);
        }
    }
}
