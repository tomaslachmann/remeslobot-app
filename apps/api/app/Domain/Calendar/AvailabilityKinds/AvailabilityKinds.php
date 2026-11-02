<?php

namespace App\Domain\Calendar\AvailabilityKinds;

use App\Domain\Calendar\AppointmentKind;
use App\Support\Registry\UniqueNames;
use InvalidArgumentException;

final class AvailabilityKinds
{
    /** @var array<string, AvailabilityKind> */
    private array $kinds;

    /** @param iterable<AvailabilityKind> $kinds */
    public function __construct(iterable $kinds)
    {
        $this->kinds = UniqueNames::index($kinds, fn (AvailabilityKind $kind) => $kind->kind()->value, 'Druh termínu');
    }

    public function get(AppointmentKind $kind): AvailabilityKind
    {
        return $this->kinds[$kind->value] ?? throw new InvalidArgumentException("Druh termínu {$kind->value} nemá registrovaný výpočet.");
    }
}
