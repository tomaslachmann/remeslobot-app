<?php

namespace App\Domain\Company\Events;

use App\Domain\Events\EventType;
use App\Domain\Events\Schema\Field;

/**
 * Firma se přejmenovala. Nové jméno je jen ve firmě, v logu jen verze (ADR 0040).
 */
final class CompanyRenamed implements EventType
{
    public function name(): string
    {
        return 'company.renamed';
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
        return ['version' => Field::integer()];
    }
}
