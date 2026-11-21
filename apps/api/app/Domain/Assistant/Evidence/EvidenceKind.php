<?php

namespace App\Domain\Assistant\Evidence;

use App\Support\Registry\Named;

/**
 * Druh záznamu, o který se smí opřít nabídka z pozorování (`propose_rule` s `evidence`, #1214): jméno je druh
 * v adrese (`proposals/<uuid>`). Další druhy (zápis poptávky #1217, kroky #433) přidají jejich tickety modulem.
 */
interface EvidenceKind extends Named
{
    /**
     * Smí se nabídka opřít o záznam s ID `$id` ve firmě z kontextu? Cizí, neexistující i záznam, který podle pravidla
     * druhu důkazem není (u karty nevyřízená člověkem), je `false`. Rozhoduje struktura záznamu, ne jeho text.
     */
    public function proves(string $id): bool;
}
