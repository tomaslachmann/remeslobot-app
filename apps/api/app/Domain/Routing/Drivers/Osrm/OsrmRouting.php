<?php

namespace App\Domain\Routing\Drivers\Osrm;

use App\Domain\Location\GeoPoint;
use App\Domain\Routing\Drivers\RoutingEngine;
use App\Domain\Routing\DrivingRoute;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Vlastní OSRM s mapou ČR (služba `osrm` v docker-compose), `GET /route/v1/driving/{body}`.
 *
 * `radiuses` omezí, jak daleko od bodu smí OSRM hledat silnici. Bez něj by bod za hranicí
 * přiřadil k nejbližší silnici v mapě ČR a vrátil čas k jinému místu. Výpadek i nečekaná
 * odpověď skončí jako {@see DrivingRoute::unavailable()}, ne výjimkou. Do logu aplikace jde jen stav
 * a kód odpovědi, nikdy poloha (adresa zákazníka je osobní údaj).
 */
final class OsrmRouting implements RoutingEngine
{
    public function name(): string
    {
        return 'osrm';
    }

    public function between(GeoPoint $from, GeoPoint $to): DrivingRoute
    {
        $response = $this->send($from, $to);
        if ($response === null) {
            return DrivingRoute::unavailable();
        }

        return match ($response->json('code')) {
            'Ok' => self::route($response) ?? $this->unexpected($response),
            'NoSegment' => DrivingRoute::outsideCoverage(),
            'NoRoute' => DrivingRoute::noRoute(),
            default => $this->unexpected($response),
        };
    }

    private function send(GeoPoint $from, GeoPoint $to): ?Response
    {
        $baseUrl = self::config('base_url');
        if ($baseUrl === '') {
            Log::warning('OSRM nemá nastavenou adresu.');

            return null;
        }
        $radius = self::config('snap_radius_meters');

        try {
            return Http::baseUrl($baseUrl)
                ->acceptJson()
                ->connectTimeout((int) self::config('connect_timeout'))
                ->timeout((int) self::config('timeout'))
                ->get('route/v1/driving/'.self::coordinate($from).';'.self::coordinate($to), [
                    'overview' => 'false',
                    'steps' => 'false',
                    'radiuses' => "{$radius};{$radius}",
                ]);
        } catch (ConnectionException) {
            Log::warning('OSRM neodpověděl včas.');

            return null;
        }
    }

    /** OSRM chce pořadí délka, šířka. Šest desetinných míst je přesnost na decimetry. */
    private static function coordinate(GeoPoint $point): string
    {
        return sprintf('%.6F,%.6F', $point->longitude, $point->latitude);
    }

    private static function route(Response $response): ?DrivingRoute
    {
        $duration = $response->json('routes.0.duration');
        $distance = $response->json('routes.0.distance');

        return self::isLength($duration) && self::isLength($distance)
            ? DrivingRoute::found((int) round($duration), (int) round($distance))
            : null;
    }

    /** @phpstan-assert-if-true int|float $value */
    private static function isLength(mixed $value): bool
    {
        return (is_int($value) || is_float($value)) && $value >= 0;
    }

    private function unexpected(Response $response): DrivingRoute
    {
        $code = $response->json('code');
        Log::warning('OSRM vrátil nečekanou odpověď.', ['status' => $response->status(), 'code' => is_string($code) ? $code : null]);

        return DrivingRoute::unavailable();
    }

    private static function config(string $key): string
    {
        $value = config("routing.osrm.{$key}");

        return is_scalar($value) ? (string) $value : '';
    }
}
