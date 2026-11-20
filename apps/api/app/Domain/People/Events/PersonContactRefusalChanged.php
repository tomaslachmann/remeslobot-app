<?php

namespace App\Domain\People\Events;

use App\Domain\Events\EventType;
use App\Domain\Events\Schema\Field;

/**
 * Zákazník Báře řekl „nepište mi“, nebo „zase pište“ (zákaz kontaktu, #1038); payload nese jen nový stav.
 */
final class PersonContactRefusalChanged implements EventType
{
    public function name(): string
    {
        return 'person.contact_refusal_changed';
    }

    public function version(): int
    {
        return 1;
    }

    public function aggregate(): string
    {
        return 'person';
    }

    public function payload(): array
    {
        return ['refused' => Field::boolean()];
    }
}
