<?php

namespace App\Domain\Geocoding\Drivers\GooglePlaces;

use App\Domain\Geocoding\AddressCandidate;
use App\Domain\Geocoding\GeocodedPlace;
use App\Domain\Geocoding\Geocoding;
use App\Domain\Geocoding\GeocodingResult;
use App\Domain\Geocoding\PlaceLocation;
use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Google Places API (New): `places:autocomplete` najde možnosti, `places/{id}` k vybrané přidá
 * polohu a části adresy (SKU Place Details Essentials). Ceny a podmínky jsou v #816.
 *
 * Bez klíče, při timeoutu, výpadku i nečekané odpovědi vrátí stav `unavailable`, nevyhazuje. Do
 * logu jde jen stav odpovědi a kód chyby Google, nikdy adresa ani klíč.
 */
final class GooglePlacesGeocoding implements Geocoding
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
        // Jedna relace spojí našeptávání a následný detail do jedné účtované položky.
        $session = (string) Str::uuid();
        $response = $this->send(self::SUGGESTIONS_MASK, fn (PendingRequest $http) => $http->post('places:autocomplete', [
            'input' => $address,
            'languageCode' => self::config('language'),
            'regionCode' => self::config('region'),
            'includedRegionCodes' => [self::config('region')],
            'includedPrimaryTypes' => self::ADDRESS_TYPES,
            'sessionToken' => $session,
        ]));
        if ($response === null) {
            return GeocodingResult::unavailable();
        }
        $suggestions = $response->successful() && is_array($response->json()) ? $response->json('suggestions', []) : null;
        if (! is_array($suggestions)) {
            return $this->unexpected($response);
        }
        $candidates = self::candidates($suggestions);

        return match (count($candidates)) {
            0 => GeocodingResult::notFound(),
            1 => $this->details($candidates[0]->placeId, $session),
            default => GeocodingResult::ambiguous($candidates),
        };
    }

    public function place(string $placeId): GeocodingResult
    {
        return $placeId === '' ? GeocodingResult::notFound() : $this->details($placeId, null);
    }

    public function location(string $placeId): PlaceLocation
    {
        return CachedLocation::recall($placeId) ?? PlaceLocation::from($this->place($placeId));
    }

    private function details(string $placeId, ?string $session): GeocodingResult
    {
        $query = array_filter([
            'languageCode' => self::config('language'),
            'regionCode' => self::config('region'),
            'sessionToken' => $session,
        ], fn (?string $value) => $value !== null);
        $response = $this->send(self::DETAILS_MASK, fn (PendingRequest $http) => $http->get('places/'.rawurlencode($placeId), $query));
        if ($response === null) {
            return GeocodingResult::unavailable();
        }
        if ($response->status() === 404) {
            return GeocodingResult::notFound();
        }
        $body = $response->successful() ? $response->json() : null;
        $place = is_array($body) ? self::mapped($body, $placeId) : null;
        if ($place === null) {
            return $this->unexpected($response);
        }
        CachedLocation::remember($place->placeId, $place->latitude, $place->longitude, (int) self::config('location_ttl_days'));

        return GeocodingResult::resolved($place);
    }

    /**
     * @param  array<mixed>  $suggestions
     * @return list<AddressCandidate>
     */
    private static function candidates(array $suggestions): array
    {
        $candidates = [];
        foreach ($suggestions as $suggestion) {
            $prediction = is_array($suggestion) ? ($suggestion['placePrediction'] ?? null) : null;
            $placeId = is_array($prediction) ? ($prediction['placeId'] ?? null) : null;
            $text = is_array($prediction) && is_array($prediction['text'] ?? null) ? ($prediction['text']['text'] ?? null) : null;
            if (is_string($placeId) && $placeId !== '' && is_string($text) && trim($text) !== '') {
                $candidates[] = new AddressCandidate($placeId, trim($text));
            }
        }

        return $candidates;
    }

    /**
     * @param  array<mixed>  $body
     */
    private static function mapped(array $body, string $placeId): ?GeocodedPlace
    {
        $location = $body['location'] ?? null;
        $latitude = is_array($location) ? ($location['latitude'] ?? null) : null;
        $longitude = is_array($location) ? ($location['longitude'] ?? null) : null;
        $address = $body['formattedAddress'] ?? null;
        if (! is_numeric($latitude) || ! is_numeric($longitude) || ! is_string($address) || trim($address) === '') {
            return null;
        }
        $parts = self::components($body['addressComponents'] ?? null);
        // Číslo domu bývá v `street_number`, u části adres jen v `premise`.
        $street = trim(($parts['route'] ?? '').' '.($parts['street_number'] ?? $parts['premise'] ?? ''));
        $id = $body['id'] ?? null;

        return new GeocodedPlace(
            placeId: is_string($id) && $id !== '' ? $id : $placeId,
            address: trim($address),
            street: $street === '' ? null : $street,
            city: $parts['locality'] ?? $parts['postal_town'] ?? $parts['sublocality'] ?? $parts['sublocality_level_1'] ?? null,
            postalCode: $parts['postal_code'] ?? null,
            region: $parts['administrative_area_level_1'] ?? null,
            country: $parts['country_short'] ?? $parts['country'] ?? null,
            latitude: (float) $latitude,
            longitude: (float) $longitude,
        );
    }

    /**
     * Části adresy podle typu Google; u země navíc krátký kód (`country_short`).
     *
     * @return array<string, string>
     */
    private static function components(mixed $components): array
    {
        $parts = [];
        foreach (is_array($components) ? $components : [] as $component) {
            $types = is_array($component) ? ($component['types'] ?? null) : null;
            $long = is_array($component) ? ($component['longText'] ?? null) : null;
            $short = is_array($component) ? ($component['shortText'] ?? null) : null;
            if (! is_array($types)) {
                continue;
            }
            foreach ($types as $type) {
                if (is_string($type) && is_string($long) && trim($long) !== '') {
                    $parts[$type] = trim($long);
                }
                if ($type === 'country' && is_string($short) && trim($short) !== '') {
                    $parts['country_short'] = trim($short);
                }
            }
        }

        return $parts;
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
        } catch (ConnectionException) {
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
