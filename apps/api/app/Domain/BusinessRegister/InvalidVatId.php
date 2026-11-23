<?php

namespace App\Domain\BusinessRegister;

use App\Domain\Actions\Rejection;

/**
 * Hodnota není platné DIČ. Hodnotu zpráva neopakuje: u OSVČ obsahuje DIČ rodné číslo (ADR 0040).
 */
final class InvalidVatId extends Rejection
{
    public const string CODE = 'invalid_vat_id';

    public static function create(): self
    {
        return new self(self::CODE, 'DIČ nemá tvar CZ a 8 až 10 číslic.');
    }
}
