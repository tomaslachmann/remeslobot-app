<?php

namespace App\Domain\Costs;

/**
 * Odkud náklad je. Stejné hodnoty hlídá CHECK `costs_origin_check`; účtenka z fotky má soubor
 * povinný (`costs_receipt_has_file_check`).
 *
 * TODO(#505): přibude náklad z věty bez dokladu („přidej náklady za cestu k Novákovi 2000 Kč“)
 * i s migrací CHECKu; zapíše se stejnou akcí {@see Actions\RecordCost} bez souboru.
 */
enum CostOrigin: string
{
    case ReceiptPhoto = 'receipt_photo';

    /**
     * Má náklad tohoto původu povinně fotku? Stejně jako `costs_receipt_has_file_check`. Dnes je
     * jediný původ účtenka z fotky; TODO(#505): náklad z věty fotku mít nemusí.
     */
    public function requiresFile(): bool
    {
        return true;
    }
}
