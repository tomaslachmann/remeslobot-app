<?php

namespace App\Domain\Company\BankAccounts;

use App\Domain\Actions\Rejection;

/**
 * Hodnota není platné české číslo účtu. Hodnotu zpráva neopakuje: číslo účtu OSVČ je osobní údaj (ADR 0040).
 */
final class InvalidAccountNumber extends Rejection
{
    public const string CODE = 'invalid_account_number';

    public static function create(): self
    {
        return new self(self::CODE, 'Číslo účtu nemá tvar předčíslí-číslo/kód banky nebo nesedí jeho kontrolní součet.');
    }
}
