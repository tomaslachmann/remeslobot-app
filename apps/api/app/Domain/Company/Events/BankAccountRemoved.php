<?php

namespace App\Domain\Company\Events;

use App\Domain\Company\Actions\RemoveBankAccount;
use App\Domain\Events\EventType;
use App\Domain\Events\Schema\Field;

/**
 * Firma odebrala bankovní účet ({@see RemoveBankAccount}). Číslo účtu v payloadu není,
 * je to osobní údaj (ADR 0040); jen verze firmy a odkaz na odebraný účet z události `company.bank_account_added`.
 */
final class BankAccountRemoved implements EventType
{
    public function name(): string
    {
        return 'company.bank_account_removed';
    }

    public function version(): int
    {
        return 1;
    }

    public function aggregate(): string
    {
        return 'company';
    }

    public function payload(): array
    {
        return ['version' => Field::integer(), 'bank_account_id' => Field::id()];
    }
}
