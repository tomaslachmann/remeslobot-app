<?php

namespace App\Domain\Costs\Receipts;

use App\Domain\Files\Retention\RetentionClass;

/**
 * Uchování fotky účtenky: drží se s nákladem a nemaže se (zakladatel 23. 11. 2026 v #504, „Podle
 * účetní“). Lhůtu určí účetní.
 *
 * TODO(#487): lhůta uchování účtenek podle účetní.
 * Fotka z rozhovoru zůstává po zápisu nákladu ve třídě `conversation_file`; před výmazem ji drží cizí klíč nákladu
 * (`costs.file_id`).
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
