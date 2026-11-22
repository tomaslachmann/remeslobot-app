<?php

namespace App\Domain\Company\Events;

use App\Domain\Events\EventType;
use App\Domain\Events\Schema\Field;

/**
 * Firma dostala bankovní účet (#271). Číslo účtu ani IBAN v payloadu nejsou: u OSVČ jsou to osobní údaje
 * (ADR 0040). Jen verze firmy, odkaz na účet (auditní stopa, který účet kdy přibyl) a jestli je výchozí.
 */
final class BankAccountAdded implements EventType
{
    public function name(): string
    {
        return 'company.bank_account_added';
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
        return ['version' => Field::integer(), 'bank_account_id' => Field::id(), 'default' => Field::boolean()];
    }
}
