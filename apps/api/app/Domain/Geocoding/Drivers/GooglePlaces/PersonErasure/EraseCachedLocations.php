<?php

namespace App\Domain\Geocoding\Drivers\GooglePlaces\PersonErasure;

use App\Domain\Geocoding\Drivers\GooglePlaces\CachedLocation;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Smaže paměť poloh firmy po potvrzeném výmazu člověka ({@see LocationsErasureStep}). Opakování nic nezmění. */
final class EraseCachedLocations implements ShouldQueue
{
    use Queueable;

    public function __construct(public string $companyId) {}

    public function handle(): void
    {
        CachedLocation::forgetCompany($this->companyId);
    }
}
