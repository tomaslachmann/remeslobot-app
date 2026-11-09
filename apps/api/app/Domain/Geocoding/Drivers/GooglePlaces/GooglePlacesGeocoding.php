<?php

namespace App\Domain\Geocoding\Drivers\GooglePlaces;

use App\Domain\Geocoding\Drivers\GeocodingDriver;
use App\Domain\Geocoding\GeocodingResult;
use App\Domain\Geocoding\PlaceLocation;
use Closure;
use Illuminate\Http\Client\HttpClientException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Google Places API (New): `places:autocomplete` najde návrhy, `places/{id}` k potvrzenému přidá
 * polohu a části adresy (SKU Place Details Essentials). Ceny a podmínky jsou v #816.
 *
 * Bez klíče, při timeoutu, výpadku i nečekané odpovědi vrátí stav `unavailable`, nevyhazuje. Do
 * logu jde jen stav odpovědi a kód chyby Google, nikdy adresa ani klíč.
 */
final class GooglePlacesGeocoding implements GeocodingDriver
{
    private const string SUGGESTIONS_MASK = 'suggestions.placePrediction.placeId,suggestions.placePrediction.text.text';

    private const string DETAILS_MASK = 'id,formattedAddress,addressComponents,location';

    /** Jen konkrétní adresy; české adresy bez ulice bývají u Google `premise`. */
    private const array ADDRESS_TYPES = ['street_address', 'premise', 'subpremise'];

    public function name(): string
    {
        return 'google_places';
    }

    public function search(string $address): GeocodingResult
    {
        if (trim($address) === '') {
            return GeocodingResult::notFound();
        }
        $response = $this->send(self::SUGGESTIONS_MASK, fn (PendingRequest $http) => $http->post('places:autocomplete', [
            'input' => $address,
            'languageCode' => self::config('language'),
            'regionCode' => self::config('region'),
            'includedRegionCodes' => [self::config('region')],
            'includedPrimaryTypes' => self::ADDRESS_TYPES,
        ]));
        if ($response === null) {
            return GeocodingResult::unavailable();
        }
        $suggestions = $response->successful() && is_array($response->json()) ? $response->json('suggestions', []) : null;
        $candidates = is_array($suggestions) ? GooglePlacesMapper::candidates($suggestions) : null;
        if ($candidates === null) {
            return $this->unexpected($response);
        }

        return $candidates === [] ? GeocodingResult::notFound() : GeocodingResult::needsConfirmation($candidates);
    }

    public function place(string $placeId): GeocodingResult
    {
        if ($placeId === '') {
            return GeocodingResult::notFound();
        }
        $query = ['languageCode' => self::config('language'), 'regionCode' => self::config('region')];
        $response = $this->send(self::DETAILS_MASK, fn (PendingRequest $http) => $http->get('places/'.rawurlencode($placeId), $query));
        if ($response === null) {
            return GeocodingResult::unavailable();
        }
        // Jiná 404 než odpověď Google znamená špatnou cestu nebo proxy, ne zastaralé místo.
        if ($response->status() === 404 && $response->json('error.status') === 'NOT_FOUND') {
            return GeocodingResult::notFound();
        }
        $body = $response->successful() ? $response->json() : null;
        $place = is_array($body) ? GooglePlacesMapper::place($body, $placeId) : null;
        if ($place === null) {
            return $this->unexpected($response);
        }
        // Pod požadovaným ID: pod ním se poloha příště hledá, i když Google vrátí novější.
        CachedLocation::remember($placeId, $place->latitude, $place->longitude, (int) self::config('location_ttl_days'));

        return GeocodingResult::resolved($place);
    }

    public function location(string $placeId): PlaceLocation
    {
        return CachedLocation::recall($placeId) ?? PlaceLocation::from($this->place($placeId));
    }

    /**
     * @param  Closure(PendingRequest): Response  $request
     *
     * @param-immediately-invoked-callable $request
     */
    private function send(string $fieldMask, Closure $request): ?Response
    {
        if (self::config('api_key') === '') {
            Log::warning('Google Places nemá nastavený klíč, adresy se neověřují.');

            return null;
        }
        $http = Http::baseUrl(self::config('base_url'))
            ->acceptJson()
            ->asJson()
            ->withHeaders(['X-Goog-Api-Key' => self::config('api_key'), 'X-Goog-FieldMask' => $fieldMask])
            ->connectTimeout((int) self::config('connect_timeout'))
            ->timeout((int) self::config('timeout'));

        try {
            return $request($http);
        } catch (HttpClientException) {
            Log::warning('Google Places neodpověděl včas.');

            return null;
        }
    }

    private function unexpected(Response $response): GeocodingResult
    {
        $code = $response->json('error.status');
        Log::warning('Google Places vrátil nečekanou odpověď.', ['status' => $response->status(), 'code' => is_string($code) ? $code : null]);

        return GeocodingResult::unavailable();
    }

    private static function config(string $key): string
    {
        $value = config("geocoding.google_places.{$key}");

        return is_scalar($value) ? (string) $value : '';
    }
}
