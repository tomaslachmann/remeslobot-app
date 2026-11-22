<?php

namespace App\Domain\Geocoding\Drivers\Fake;

use App\Domain\Geocoding\AddressCandidate;
use App\Domain\Geocoding\Drivers\GeocodingDriver;
use App\Domain\Geocoding\GeocodedPlace;
use App\Domain\Geocoding\GeocodingResult;
use App\Domain\Geocoding\PlaceLocation;

/**
 * Geocoding bez sítě pro testy. Návrhy se mu nastaví předem na přesný text adresy; dotaz nijak
 * neporovnává ani neupravuje, jen si ho zapamatuje. Neznámá adresa není nalezená, výpadek
 * nastaví {@see unavailable()}.
 */
final class FakeGeocoding implements GeocodingDriver
{
    /** @var array<string, list<AddressCandidate>> */
    private array $offers = [];

    /** @var array<string, GeocodedPlace> */
    private array $places = [];

    private bool $down = false;

    /** @var list<string> */
    private array $queries = [];

    /** @var list<string> */
    private array $placeQueries = [];

    public function name(): string
    {
        return 'fake';
    }

    public function search(string $address): GeocodingResult
    {
        $this->queries[] = $address;
        $candidates = $this->offers[$address] ?? null;

        return match (true) {
            $this->down => GeocodingResult::unavailable(),
            $candidates === null => GeocodingResult::notFound(),
            default => GeocodingResult::needsConfirmation($candidates),
        };
    }

    public function place(string $placeId): GeocodingResult
    {
        $this->placeQueries[] = $placeId;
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

    /** Na přesně tuto adresu vrátí tyto návrhy. */
    public function offer(string $address, AddressCandidate ...$candidates): void
    {
        $this->offers[$address] = array_values($candidates);
    }

    /** Místa, která jdou najít podle `placeId` (třeba potvrzený návrh). */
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

    /** @return list<string> místa, na která se někdo ptal podle `placeId` (i jen na polohu), v pořadí */
    public function placeQueries(): array
    {
        return $this->placeQueries;
    }
}
