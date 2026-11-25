<?php

namespace App\Domain\Crystallization\Sentences;

use App\Domain\Crystallization\Block;

/**
 * Druh věty, jehož hotový blok před návrhy něco zapíše (#1482). Úzká výjimka z ADR 0042 („hotový blok
 * jde vždy ke schválení“): zapisuje se jen podklad bez dopadu ven, který akce sama označí jako nepotvrzený
 * (volná položka z diktátu jako nepotvrzená položka ceníku), a ke schválení jde jeho potvrzení. Zápisy
 * provede jádro (`Dictation\Approval\BlockApproval`) po konci diktátu bez otázek, za parťáka diktujícího a s klíčem
 * z diktátu, takže opakovaný konec nic nezdvojí. Hranici „jen podklad“ drží strop verdiktu `freeOnly`: akce, která
 * má jít přes návrh nebo ven, skončí `above_ceiling`. Modul zápisy jen skládá a nic nespouští; čte ve firmě z kontextu.
 */
interface WritesBeforeProposals
{
    /** @return list<BlockWrite> */
    public function writes(Block $block): array;
}
