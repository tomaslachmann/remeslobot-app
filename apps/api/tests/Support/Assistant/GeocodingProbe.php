<?php

namespace Tests\Support\Assistant;

use App\Domain\Geocoding\Geocoding;
use App\Domain\Geocoding\GeocodingResult;
use App\Domain\Geocoding\PlaceLocation;
use Closure;

/**
 * Geocoding, který při hledání adresy zavolá `$onSearch` a nic nenajde: test se tak dostane do
 * chvíle, kdy nástroj čeká na mapu (co je kolem něj otevřené, co se mezitím změnilo).
 */
final readonly class GeocodingProbe implements Geocoding
{
    /** @param  Closure(): void  $onSearch */
    public function __construct(private Closure $onSearch) {}

    /** Nahradí geocoding aplikace sondou. */
    public static function install(Closure $onSearch): void
    {
        app()->instance(Geocoding::class, new self($onSearch));
    }

    public function search(string $address): GeocodingResult
    {
        ($this->onSearch)();

        return GeocodingResult::notFound();
    }

    public function place(string $placeId): GeocodingResult
    {
        return GeocodingResult::notFound();
    }

    public function location(string $placeId): PlaceLocation
    {
        return PlaceLocation::from(GeocodingResult::notFound());
    }
}
