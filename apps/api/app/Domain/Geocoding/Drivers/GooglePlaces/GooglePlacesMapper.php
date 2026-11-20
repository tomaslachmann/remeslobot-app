<?php

namespace App\Domain\Geocoding\Drivers\GooglePlaces;

use App\Domain\Geocoding\AddressCandidate;
use App\Domain\Geocoding\GeocodedPlace;
use App\Domain\Location\GeoPoint;

/** Překlad odpovědí Google Places (New) do výsledků portu. Bez sítě a bez stavu. */
final class GooglePlacesMapper
{
    /**
     * Návrhy z `places:autocomplete`. Neúplná položka znamená změněné API: celá odpověď je null,
     * aby se z vadných dat nestalo tiché „nenalezeno“.
     *
     * @param  array<mixed>  $suggestions
     * @return list<AddressCandidate>|null
     */
    public static function candidates(array $suggestions): ?array
    {
        $candidates = [];
        foreach ($suggestions as $suggestion) {
            $candidate = is_array($suggestion) ? self::candidate($suggestion['placePrediction'] ?? null) : null;
            if ($candidate === null) {
                return null;
            }
            $candidates[] = $candidate;
        }

        return $candidates;
    }

    /**
     * Místo z `places/{id}`; null, když chybí poloha nebo text adresy.
     *
     * @param  array<mixed>  $body
     */
    public static function place(array $body, string $placeId): ?GeocodedPlace
    {
        $location = $body['location'] ?? null;
        $latitude = is_array($location) ? ($location['latitude'] ?? null) : null;
        $longitude = is_array($location) ? ($location['longitude'] ?? null) : null;
        $address = $body['formattedAddress'] ?? null;
        if (! is_numeric($latitude) || ! is_numeric($longitude) || ! is_string($address) || trim($address) === '') {
            return null;
        }
        $parts = self::components($body['addressComponents'] ?? null);
        $street = trim(($parts['route'] ?? '').' '.self::houseNumber($parts));
        $id = $body['id'] ?? null;

        return new GeocodedPlace(
            placeId: is_string($id) && $id !== '' ? $id : $placeId,
            address: trim($address),
            street: $street === '' ? null : $street,
            city: $parts['locality'] ?? $parts['postal_town'] ?? $parts['sublocality'] ?? $parts['sublocality_level_1'] ?? null,
            postalCode: $parts['postal_code'] ?? null,
            region: $parts['administrative_area_level_1'] ?? null,
            country: $parts['country_short'] ?? $parts['country'] ?? null,
            point: new GeoPoint((float) $latitude, (float) $longitude),
        );
    }

    /**
     * České číslo domu: `premise` je číslo popisné, `street_number` orientační („300/8“). Kterékoli
     * z nich může chybět a pak zbývá to druhé. Strukturovaná pole Google, ne rozbor textu.
     *
     * @param  array<string, string>  $parts
     */
    private static function houseNumber(array $parts): string
    {
        return implode('/', array_filter([$parts['premise'] ?? null, $parts['street_number'] ?? null]));
    }

    private static function candidate(mixed $prediction): ?AddressCandidate
    {
        $placeId = is_array($prediction) ? ($prediction['placeId'] ?? null) : null;
        $text = is_array($prediction) && is_array($prediction['text'] ?? null) ? ($prediction['text']['text'] ?? null) : null;

        return is_string($placeId) && $placeId !== '' && is_string($text) && trim($text) !== ''
            ? new AddressCandidate($placeId, trim($text))
            : null;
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
}
