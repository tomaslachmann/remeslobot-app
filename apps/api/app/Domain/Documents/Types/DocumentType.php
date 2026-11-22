<?php

namespace App\Domain\Documents\Types;

use App\Support\Registry\Named;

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
}
