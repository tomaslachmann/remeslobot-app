<?php

namespace App\Domain\Actions\Risk;

use App\Support\Registry\Named;

/**
 * Oblast samostatnosti (CONTEXT: Samostatnost; termíny, peníze, zprávy), do které patří typ akce. Typ ji deklaruje
 * statickou značkou ({@see markers()}), nikdy argumentem modelu; čte ji registr {@see ActionAreas} a z ní povolení
 * oblasti ({@see AreaPermissions}).
 *
 * Seznam oblastí je jeden: moduly oblastí šablon (`Rooms\Outbound\TemplateAreas`) jsou zároveň oblastmi akcí a registrují se pod
 * oba tagy, takže jméno oblasti akce je jméno oblasti šablony (#1613, zúžení 5. 12. 2026).
 */
interface ActionArea extends Named
{
    /**
     * Rozhraní, kterými typ akce oblast deklaruje.
     *
     * @return list<class-string>
     */
    public function markers(): array;

    /**
     * Výchozí úroveň samostatnosti oblasti pro každou firmu (#1791): stav prvního dne je v kódu, ne v datech.
     * TODO(#1446): dohoda o samostatnosti ji přebije ({@see DefaultAreaPermissions}).
     */
    public function defaultLevel(): AutonomyLevel;
}
