<?php

namespace App\Domain\Company\ReducedMode;

use App\Support\Registry\Named;

/**
 * Důvod úsporného režimu firmy (`companies.mode_reason`, CONTEXT: Úsporný režim). Modul v registru
 * {@see ReducedModeReasons}; jádro se podle důvodu nevětví. Nový důvod = nový modul a registrace.
 */
interface ReducedModeReason extends Named
{
    /** Důvod z předplatného: vstup vyžaduje zapnuté platby a přijatá platba ho ukončí. */
    public function fromSubscription(): bool;

    /**
     * Úsporný režim kvůli útratě za model (tvrdý strop, ADR 0042). Stav stropu útraty je v něm
     * `Hard` a začátkem dalšího kalendářního měsíce v pásmu firmy se firma sama vrátí do stavu
     * před ním (rozhodnutí zakladatele 16. 11. 2026, #1118). Důvod mimo útratu skončí jen akcí
     * přepínače a důvod z útraty ho nepřepíše.
     */
    public function fromSpending(): bool;

    /**
     * Proč firma v úsporném režimu je, pro řemeslníka: slovo od slova jako na obrazovce Účet (`accountTexts.ts`
     * v mobilu), jen bez věty o zákaznících. Stojí u toho, co v úsporném režimu nejde, třeba čtení nahlas (#2475).
     */
    public function explanation(): string;
}
