<?php

namespace App\Domain\Assistant\Context\Dossier\OpenItems\Calendar;

use App\Domain\Assistant\Context\Dossier\OpenItems\OpenItemSource;
use App\Domain\Calendar\Entries\Absence\AbsenceEntries;
use App\Domain\Company\Company;
use Carbon\CarbonImmutable;

/**
 * Řemeslník je pryč (#1610): trvající nepřítomnost s prvním dnem a dnem návratu, v den návratu s `returns_today`. Je to fakt,
 * ne pokyn: co řemeslníkovi poslat hned a co počká do ranního shrnutí v den návratu, rozhoduje Bára z kontextu, kód žádné
 * pravidlo nemá. Důvod se nikde neukládá, takže ve složce není. Stejně ve složce člověka, zakázky i firmy: rozhodnutí
 * o zprávě pro řemeslníka přichází z každého z nich. Ukončená nepřítomnost ve složce není.
 */
final readonly class AbsenceItems implements OpenItemSource
{
    public const string NAME = 'tradesman_absence';

    public function __construct(private AbsenceEntries $absences) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function of(array $focus, CarbonImmutable $now, int $limit): array
    {
        return array_slice($this->absences->around(Company::current()->timezone->localDate($now)), 0, $limit);
    }
}
