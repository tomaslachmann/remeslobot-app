<?php

namespace App\Domain\Costs;

/**
 * Odkud náklad vznikl, i když se k němu později připojí doklad.
 * Hodnoty hlídá CHECK costs_origin_check.
 */
enum CostOrigin: string
{
    case ReceiptPhoto = 'receipt_photo';
    case Spoken = 'spoken';

    public function requiresFile(): bool
    {
        return $this === self::ReceiptPhoto;
    }
}
