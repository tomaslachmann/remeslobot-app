<?php

namespace App\Domain\Appointments\Travel;

use App\Domain\Company\HomeBase\HomeBase;
use App\Support\Time\TimeRange;

/**
 * Volné okno a termíny téhož dne, mezi kterými leží: odkud do něj člen jede a kam z něj. Na straně
 * bez termínu jede z výchozího místa nebo se do něj vrací: `$day` je úsek od začátku prvního volného
 * okna toho dne po konec posledního, tedy nejdřív, kdy z výchozího místa vyjíždí, a nejpozději, kdy
 * je zpět.
 */
final readonly class WindowLegs
{
    public function __construct(
        public TimeRange $window,
        public ?TravelNeighbour $before,
        public ?TravelNeighbour $after,
        public TimeRange $day,
    ) {}

    /**
     * Okno, do kterého se čas `$during` vejde celý; `null` = v žádném není.
     *
     * @param  list<self>  $legs
     */
    public static function around(array $legs, TimeRange $during): ?self
    {
        return array_find($legs, fn (self $leg): bool => $leg->window->contains($during));
    }

    /**
     * Otisk toho, z čeho {@see WindowTravel} cestu do okna a z něj počítá: cíl, sousední termíny (místo a čas), a kde
     * termín není, výchozí místo a začátek nebo konec dne. Dokud se nezmění, platí i spočítaná cesta, takže okno jde
     * ověřit bez sítě ({@see ReachableTimes::stillReachable()}). `null` = cíl neznáme a okno je jen podle kalendáře.
     */
    public function basis(?string $destinationPlaceId, ?HomeBase $home): ?string
    {
        if ($destinationPlaceId === null) {
            return null;
        }
        $from = $home === null || ($home->placeId === null && $home->point === null) ? null : [$home->placeId, $home->point?->latitude, $home->point?->longitude];
        $side = fn (?TravelNeighbour $neighbour, int $day): ?array => match (true) {
            $neighbour !== null => $neighbour->placeId === null ? null : [$neighbour->placeId, $neighbour->at->getTimestamp()],
            default => $from === null ? null : [$from, $day],
        };

        return substr(hash('sha256', json_encode([
            $destinationPlaceId,
            $side($this->before, $this->day->start->getTimestamp()),
            $side($this->after, $this->day->end->getTimestamp()),
        ], JSON_THROW_ON_ERROR)), 0, 16);
    }
}
