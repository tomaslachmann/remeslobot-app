<?php

namespace App\Domain\Company\Events;

use App\Domain\Documents\PriceBases\PriceBases;
use App\Domain\Events\EventType;
use App\Domain\Events\Schema\Field;

/**
 * Firmě se změnil základ ceny (#526): ceny v ceníku teď znamenají `price_basis` (jméno modulu z {@see PriceBases}).
 * Čísla položek se nezměnila, jen jejich význam.
 */
final class PriceBasisChanged implements EventType
{
    public function name(): string
    {
        return 'company.price_basis_changed';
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
        return [
            'price_basis' => Field::oneOf(...PriceBases::registered()->names()),
            'version' => Field::integer(),
        ];
    }
}
