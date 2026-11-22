<?php

namespace App\Domain\Company\Events;

use App\Domain\Events\EventType;
use App\Domain\Events\Schema\Field;

/**
 * Firma má jiný výchozí bankovní účet (#271). Číslo účtu v payloadu není, je to osobní údaj (ADR 0040); jen verze
 * firmy a odkaz na nový výchozí účet, aby šlo zpětně zjistit, který účet byl kdy výchozí.
 */
final class DefaultBankAccountChanged implements EventType
{
    public function name(): string
    {
        return 'company.default_bank_account_changed';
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
