<?php

namespace App\Domain\Documents\Types;

use App\Support\Registry\Named;
use LogicException;

/**
 * Typ dokladu (CONTEXT: Doklad; ADR 0039): modul v registru {@see DocumentTypes}. Každý typ má vlastní
 * číselnou řadu pod svým jménem, takže faktura a dobropis se číslují nezávisle. Jádro se podle typu
 * nevětví: co typ odlišuje, říká modul.
 */
interface DocumentType extends Named
{
    /**
     * Jméno typu dokladu, který tento typ opravuje (dobropis fakturu), nebo `null`, když typ nic
     * neopravuje. Doklad typu, který něco opravuje, musí odkazovat na vystavený doklad tohoto typu.
     */
    public function corrects(): ?string;

    /** Kód typu dokladu `DocumentType` v ISDOC 6.0.2 (1 faktura, 2 dobropis…). */
    public function isdocCode(): int;

    /**
     * Číslo dokladu, jak ho čte člověk, PDF (#272) i ISDOC (ADR 0048, rozhodnutí zakladatele 22. 11. 2026
     * v #48: „Faktura = VS, dobropis s D“). `$year` je rok číselné řady, `$number` pořadí v ní.
     *
     * @throws LogicException když se pořadí do čísla nevejde
     */
    public function documentNumber(int $year, int $number): string;

    /**
     * Variabilní symbol dokladu (#271): jen číselná část čísla dokladu, bez předpony typu (ADR 0048).
     *
     * @throws LogicException když se pořadí do čísla nevejde
     */
    public function paymentReference(int $year, int $number): string;
}
