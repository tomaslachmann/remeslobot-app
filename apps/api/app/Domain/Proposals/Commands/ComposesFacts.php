<?php

namespace App\Domain\Proposals\Commands;

/**
 * Příkaz, jehož text karty je složený z faktů, které vstup karty nese jako snímek z doby vzniku (#1717, živé ověření
 * 18. 12. 2026 B1'): položky a součty dokladu, ze kterých vyšla částka ve znění. Snímek zůstává na kartě, i když se
 * doklad později přepíše (úprava položek na kartě přepíše verzi nabídky, stará karta svůj náhled nese dál).
 */
interface ComposesFacts extends ComposesText
{
    /**
     * Fakta, ze kterých je text karty se vstupem `$input` složený, ve tvaru k vyslovení (částky jen jako
     * `SpokenAmount`); nic se nepočítá, jen se čte snímek ve vstupu. Prázdné, když je vstup nenese. Ve firmě z kontextu.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function composedFacts(array $input): array;
}
