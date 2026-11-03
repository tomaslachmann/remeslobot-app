<?php

namespace App\Domain\Crystallization\Transcript;

use InvalidArgumentException;

/**
 * Finální segmenty diktátu v pořadí, v jakém přišly, až po aktuální okno včetně. Pořadí
 * rozhoduje, jestli segment přišel až po ztuhnutí slotu; na tvaru `segment_id` nezáleží.
 */
final readonly class Transcript
{
    /** @var non-empty-list<TranscriptSegment> */
    private array $segments;

    /** @var array<string, int> pořadí segmentu podle `segment_id` */
    private array $positions;

    /** @param  list<TranscriptSegment>  $segments */
    public function __construct(array $segments)
    {
        if ($segments === []) {
            throw new InvalidArgumentException('Přepis okna nemá žádný segment.');
        }

        $positions = [];

        foreach ($segments as $position => $segment) {
            if (isset($positions[$segment->id])) {
                throw new InvalidArgumentException("Segment {$segment->id} je v přepisu dvakrát.");
            }

            $positions[$segment->id] = $position;
        }

        $this->segments = $segments;
        $this->positions = $positions;
    }

    public function find(string $segmentId): ?TranscriptSegment
    {
        $position = $this->positions[$segmentId] ?? null;

        return $position === null ? null : $this->segments[$position];
    }

    /** Přišel segment `$segmentId` až po segmentu `$earlierId`? Neznámý segment nepřišel. */
    public function cameAfter(string $segmentId, string $earlierId): bool
    {
        $position = $this->positions[$segmentId] ?? null;
        $earlier = $this->positions[$earlierId] ?? null;

        return $position !== null && $earlier !== null && $position > $earlier;
    }

    /** Poslední segment, který model v okně viděl. */
    public function last(): TranscriptSegment
    {
        return $this->segments[count($this->segments) - 1];
    }
}
