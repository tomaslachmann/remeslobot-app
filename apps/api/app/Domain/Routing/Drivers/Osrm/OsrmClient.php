<?php

namespace App\Domain\Routing\Drivers\Osrm;

use App\Domain\Location\GeoPoint;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Dotaz na vlastní OSRM (služba `osrm` v docker-compose), `GET /{služba}/v1/driving/{body}`.
 *
 * `radiuses` omezí, jak daleko od bodu smí OSRM hledat silnici. Bez něj by bod za hranicí
 * přiřadil k nejbližší silnici v mapě ČR a vrátil čas k jinému místu. Do logu aplikace jde jen
 * stav a kód odpovědi, nikdy poloha (adresa zákazníka je osobní údaj).
 */
final class OsrmClient
{
    /**
     * @param  list<GeoPoint>  $points
     * @param  array<string, string>  $query
     * @return Response|null `null`, když služba nemá adresu nebo neodpověděla včas
     */
    public function get(string $service, array $points, array $query): ?Response
    {
        $baseUrl = self::config('base_url');
        if ($baseUrl === '') {
            Log::warning('OSRM nemá nastavenou adresu.');

            return null;
        }
        $radiuses = implode(';', array_fill(0, count($points), self::config('snap_radius_meters')));

        try {
            return Http::baseUrl($baseUrl)
                ->acceptJson()
                ->connectTimeout((int) self::config('connect_timeout'))
                ->timeout((int) self::config('timeout'))
                ->get("{$service}/v1/driving/".implode(';', array_map(self::coordinate(...), $points)), [...$query, 'radiuses' => $radiuses]);
        } catch (ConnectionException) {
            Log::warning('OSRM neodpověděl včas.');

            return null;
        }
    }

    public function logUnexpected(Response $response): void
    {
        $code = $response->json('code');
        Log::warning('OSRM vrátil nečekanou odpověď.', ['status' => $response->status(), 'code' => is_string($code) ? $code : null]);
    }

    /** @phpstan-assert-if-true int|float $value */
    public static function isLength(mixed $value): bool
    {
        return (is_int($value) || is_float($value)) && $value >= 0;
    }

    /** OSRM chce pořadí délka, šířka. Šest desetinných míst je přesnost na decimetry. */
    private static function coordinate(GeoPoint $point): string
    {
        return sprintf('%.6F,%.6F', $point->longitude, $point->latitude);
    }

    private static function config(string $key): string
    {
        $value = config("routing.osrm.{$key}");

        return is_scalar($value) ? (string) $value : '';
    }
}
