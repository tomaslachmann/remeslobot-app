<?php

namespace App\Domain\Appointments\Travel;

use Carbon\CarbonImmutable;

/**
 * Sousední termín volného okna: kdy u něj člen končí (termín před oknem) nebo začíná (termín po
 * okně) a kde je. Místo je odkaz na ověřené místo realizace jeho zakázky; `null`, když zakázka
 * ověřené místo nemá.
 */
final readonly class TravelNeighbour
{
    public function __construct(public CarbonImmutable $at, public ?string $placeId) {}
}
