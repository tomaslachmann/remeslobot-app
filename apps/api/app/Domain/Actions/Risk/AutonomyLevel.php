<?php

namespace App\Domain\Actions\Risk;

/**
 * Úroveň samostatnosti v oblasti (CONTEXT: Samostatnost): zeptá se, nebo udělá a řekne. Výchozí úroveň dává modul
 * oblasti ({@see ActionArea::defaultLevel()}), takže platí pro každou firmu bez dat a bez migrace (#1791).
 * TODO(#1446): úroveň „sama“ a dohoda o samostatnosti, která výchozí úroveň přebije.
 */
enum AutonomyLevel: string
{
    /** Parťák se zeptá: z úkonu je návrh (karta), dokud řemeslník nerozhodne. */
    case Ask = 'ask';

    /** Parťák úkon udělá a řemeslník dostane oznámení. */
    case DoAndTell = 'do_and_tell';

    /** Dostane parťák na této úrovni povolení oblasti ({@see AreaPermissions})? */
    public function grants(): bool
    {
        return $this !== self::Ask;
    }
}
