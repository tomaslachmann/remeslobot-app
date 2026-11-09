<?php

namespace App\Domain\Geocoding\Drivers\Fake;

use App\Domain\Geocoding\AddressCandidate;
use App\Domain\Geocoding\GeocodedPlace;
use App\Domain\Geocoding\Geocoding;
use App\Domain\Geocoding\GeocodingResult;
use App\Domain\Geocoding\PlaceLocation;

/**
 * Geocoding bez sítě pro testy. Odpovědi se mu nastaví předem na přesný text adresy; dotaz nijak
 * neporovnává ani neupravuje, jen si ho zapamatuje. Neznámá adresa není nalezená, výpadek
 * nastaví {@see unavailable()}.
 */
final class FakeGeocoding implements Geocoding
{
    /** @var array<string, GeocodingResult> */
    private array $answers = [];

    /** @var array<string, GeocodedPlace> */
    private array $places = [];

    private bool $down = false;

    /** @var list<string> */
    private array $queries = [];

    public function name(): string
    {
        return 'fake';
    }

    public function search(string $address): GeocodingResult
    {
        $this->queries[] = $address;

        return $this->down ? GeocodingResult::unavailable() : ($this->answers[$address] ?? GeocodingResult::notFound());
    }

    public function place(string $placeId): GeocodingResult
    {
        $place = $this->places[$placeId] ?? null;

        return match (true) {
            $this->down => GeocodingResult::unavailable(),
            $place === null => GeocodingResult::notFound(),
            default => GeocodingResult::resolved($place),
        };
    }

    public function location(string $placeId): PlaceLocation
    {
        return PlaceLocation::from($this->place($placeId));
    }

    /** Na přesně tuto adresu vrátí jedno jisté místo (a najde ho i podle `placeId`). */
    public function resolve(string $address, GeocodedPlace $place): void
    {
        $this->answers[$address] = GeocodingResult::resolved($place);
        $this->add($place);
    }

    /** Na přesně tuto adresu vrátí víc možností, ze kterých musí vybrat člověk. */
    public function offer(string $address, AddressCandidate ...$candidates): void
    {
        $this->answers[$address] = GeocodingResult::ambiguous(array_values($candidates));
    }

    /** Místa, která jdou najít podle `placeId` (třeba možnost, kterou si člověk vybral). */
    public function add(GeocodedPlace ...$places): void
    {
        foreach ($places as $place) {
            $this->places[$place->placeId] = $place;
        }
    }

    /** Poskytovatel neodpovídá (výpadek, chybějící klíč). */
    public function unavailable(bool $down = true): void
    {
        $this->down = $down;
    }

    /** @return list<string> dotazy v pořadí, jak přišly */
    public function queries(): array
    {
        return $this->queries;
    }
}
