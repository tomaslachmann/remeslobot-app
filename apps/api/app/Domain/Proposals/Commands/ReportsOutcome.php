<?php

namespace App\Domain\Proposals\Commands;

use App\Domain\Actions\Result;

/**
 * Příkaz, jehož provedení nese fakt, který se po souhlasu nesmí ztratit bez stopy (#1113: nezodpovězené zprávy
 * sloučeného člověka už nejsou vstupem tahu zákazníka). Věta souhlasu schválení („Schváleno, je to hotové.“) ho
 * doplní, takže ho Bára v rozhovoru řemeslníka uvidí. Slova rozhodnutí ({@see DescribesDecision}) výsledek provedení neznají;
 * jádro se podle příkazu nevětví, zeptá se modulu.
 */
interface ReportsOutcome extends DeferredCommand
{
    /** Doplněk věty souhlasu z úspěšného výsledku provedení, ve firmě z kontextu; `null`, když není co dodat. */
    public function outcomeNote(Result $result): ?string;
}
