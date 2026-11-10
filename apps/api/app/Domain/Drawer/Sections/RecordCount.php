<?php

namespace App\Domain\Drawer\Sections;

use App\Domain\Actions\Actor;
use App\Domain\Actions\Rejection;
use App\Domain\Drawer\Records\RecordKinds;
use LogicException;

/** Údaj na dlaždici přihrádky z počtu záznamů druhu (návrh 10b). */
final readonly class RecordCount
{
    public function __construct(private RecordKinds $kinds) {}

    /**
     * Počet záznamů druhu `$kind` s filtry `$filters`. Počítá registr druhů, takže platí totéž co
     * pro výpis: firma aktéra i pevná hranice druhu.
     *
     * @param  array<string, mixed>  $filters
     */
    public function of(string $kind, array $filters, Actor $actor): int
    {
        try {
            return $this->kinds->list($this->kinds->query($kind, $filters, limit: 1), $actor)->count;
        } catch (Rejection $rejection) {
            // Druh i filtr jsou z kódu, ne ze vstupu: odmítnutí tu je chyba, ne odpověď řemeslníkovi.
            throw new LogicException("Přihrádka nespočítala záznamy druhu {$kind}: ".$rejection->getMessage(), previous: $rejection);
        }
    }
}
