<?php

namespace App\Domain\Company\Events;

use App\Domain\Events\EventType;

/**
 * Firma vznikla. Jméno ani IČO v payloadu nejsou: u OSVČ jsou to osobní údaje (ADR 0040).
 */
final class CompanyCreated implements EventType
{
    public function name(): string
    {
        return 'company.created';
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
        return [];
    }
}
