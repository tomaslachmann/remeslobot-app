<?php

namespace App\Domain\Geocoding\Drivers;

use App\Domain\Geocoding\Geocoding;
use App\Domain\Geocoding\GeocodingServiceProvider;
use App\Support\Registry\Named;

/**
 * Ovladač portu geocodingu (Google Places, fake). Každý je modul v podsložce `Drivers` registrovaný
 * pod {@see GeocodingServiceProvider::DRIVERS}; vybírá se jménem v `geocoding.driver`.
 */
interface GeocodingDriver extends Geocoding, Named {}
