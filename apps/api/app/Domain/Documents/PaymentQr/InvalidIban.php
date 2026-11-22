<?php

namespace App\Domain\Documents\PaymentQr;

use App\Domain\Actions\Rejection;

/**
 * Hodnota není platný IBAN. Hodnotu zpráva neopakuje: číslo účtu OSVČ je osobní údaj (ADR 0040).
 */
final class InvalidIban extends Rejection
{
    public const string CODE = 'invalid_iban';

    public static function create(): self
    {
        return new self(self::CODE, 'IBAN nemá platný tvar nebo nesedí jeho kontrolní číslice.');
    }
}
