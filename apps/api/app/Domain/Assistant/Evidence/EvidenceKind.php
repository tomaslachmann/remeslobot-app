<?php

namespace App\Domain\Assistant\Evidence;

use App\Domain\Proposals\Subjects\SubjectRef;
use App\Support\Registry\Named;

/**
 * Druh záznamu, o který se smí opřít nabídka z pozorování (`propose_rule` s `evidence`, #1214): jméno je druh
 * v adrese (`proposals/<uuid>`, `instructions/<uuid>`). Další druhy (zápis poptávky #1217) přidají jejich tickety modulem.
 */
interface EvidenceKind extends Named
{
    /**
     * Smí se nabídka opřít o záznam s ID `$id` ve firmě z kontextu? Cizí, neexistující i záznam, který podle pravidla
     * druhu důkazem není (u karty nevyřízená člověkem), je `false`. Rozhoduje struktura záznamu, ne jeho text.
     * `$subject` je, komu se nabídka pokládá: záznam jednoho uživatele doloží jen nabídku jemu.
     */
    public function proves(string $id, SubjectRef $subject): bool;

    /** Kolik různých záznamů tohohle druhu nabídka nejméně potřebuje, ať Bára řekne jakýkoli `basis`. */
    public function minimum(): int;

    /** Po „Ne“ na nabídce se o tytéž záznamy měsíc nedá opřít další. */
    public function spentByRefusal(): bool;
}
