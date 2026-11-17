<?php

namespace App\Domain\Dictation\Fills;

use App\Domain\Crystallization\Block;
use App\Domain\Crystallization\Sentences\SentenceSlots;

/**
 * Modul, který po domluvení vyplní jeden slot kódu ({@see SentenceSlots::$codeFields}) z dat firmy,
 * ne z řeči: hodnotu, otázku s možnostmi, nebo nic, když údaj, ze kterého vychází, chybí.
 * Registruje ho {@see BlockFills}; jádro diktátu se podle slotu nevětví.
 */
interface SlotFill
{
    /** Klíč slotu kódu, který modul vyplní. */
    public function slot(): string;

    /**
     * Blok s vyplněným slotem. Hodnotu, která pořád platí (i zvolenou řemeslníkem), nechá být.
     * Čte data firmy `$companyId`.
     */
    public function fill(string $companyId, Block $block): Block;
}
