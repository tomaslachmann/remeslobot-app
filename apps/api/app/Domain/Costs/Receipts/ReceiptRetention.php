<?php

namespace App\Domain\Costs\Receipts;

use App\Domain\Files\Retention\RetentionClass;

/**
 * Uchování fotky účtenky: drží se s nákladem a nemaže se (zakladatel 23. 11. 2026 v #504, „Podle
 * účetní“). Lhůtu určí účetní.
 *
 * TODO(#487): lhůta uchování účtenek podle účetní.
 * TODO(#296): fotka z rozhovoru zůstává po zápisu nákladu ve třídě `conversation_file`, která se taky nemaže.
 *   Až #296 začne soubory z rozhovoru mazat, musí fotku s nákladem přeřadit sem, nebo ji vynechat.
 */
final class ReceiptRetention implements RetentionClass
{
    public const string NAME = 'receipt';

    public function name(): string
    {
        return self::NAME;
    }

    public function mayDelete(string $fileId): bool
    {
        return false;
    }
}
