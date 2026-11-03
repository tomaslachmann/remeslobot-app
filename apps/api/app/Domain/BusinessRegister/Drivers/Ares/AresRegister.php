<?php

namespace App\Domain\BusinessRegister\Drivers\Ares;

use App\Domain\BusinessRegister\Drivers\BusinessRegisterDriver;
use App\Domain\BusinessRegister\Ico;
use App\Domain\BusinessRegister\Lookup;
use App\Domain\BusinessRegister\RegisteredBusiness;
use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * ARES, veřejné REST API Ministerstva financí („ARES: REST API - veřejné“, verze 1.4,
 * https://ares.gov.cz/swagger-ui/). Používá `GET /ekonomicke-subjekty/{ico}` a
 * `POST /ekonomicke-subjekty/vyhledat` s filtrem `obchodniJmeno`. Bez klíče; MF omezuje
 * provoz nad 500 dotazů za minutu.
 *
 * Timeout, výpadek, chyba serveru i nečekaná odpověď skončí jako {@see Lookup::unavailable()},
 * ne výjimkou. Do logu jde jen stav odpovědi, ne dotaz (u OSVČ osobní údaj).
 */
final class AresRegister implements BusinessRegisterDriver
{
    /** Kód chyby ARES: dotaz vrací víc než 1 000 subjektů. */
    private const string TOO_MANY = 'VYSTUP_PRILIS_MNOHO_VYSLEDKU';

    /** Kód chyby ARES: subjekt neexistuje. */
    private const string NOT_FOUND = 'NENALEZENO';

    public function name(): string
    {
        return 'ares';
    }

    public function findByIco(Ico $ico): Lookup
    {
        $response = $this->send(fn (PendingRequest $http) => $http->get('ekonomicke-subjekty/'.$ico->value));
        if ($response === null) {
            return Lookup::unavailable();
        }
        if ($response->status() === 404 && $response->json('kod') === self::NOT_FOUND) {
            return Lookup::notFound();
        }
        $subject = $response->successful() ? $response->json() : null;
        $business = is_array($subject) ? AresSubject::business($subject) : null;

        return $business === null ? $this->unexpected($response) : Lookup::of([$business], 1);
    }

    public function searchByName(string $query, int $limit): Lookup
    {
        $response = $this->send(fn (PendingRequest $http) => $http->post('ekonomicke-subjekty/vyhledat', [
            'obchodniJmeno' => $query,
            'start' => 0,
            'pocet' => $limit,
        ]));
        if ($response === null) {
            return Lookup::unavailable();
        }
        // Jiné 400 než „příliš mnoho výsledků“ znamená, že se změnilo API nebo náš požadavek:
        // hlásí se jako výpadek, aby si ho provoz všiml, ne jako tiché „nenašel“.
        if ($response->status() === 400 && $response->json('subKod') === self::TOO_MANY) {
            return Lookup::tooMany();
        }
        $subjects = $response->successful() ? $response->json('ekonomickeSubjekty') : null;
        $total = $response->json('pocetCelkem');
        if (! is_array($subjects) || ! is_int($total)) {
            return $this->unexpected($response);
        }

        return Lookup::of(self::businesses($subjects, $limit), $total);
    }

    /**
     * @param  array<mixed>  $subjects
     * @return list<RegisteredBusiness>
     */
    private static function businesses(array $subjects, int $limit): array
    {
        $businesses = [];
        foreach ($subjects as $subject) {
            $business = is_array($subject) ? AresSubject::business($subject) : null;
            if ($business !== null) {
                $businesses[] = $business;
            }
        }

        return array_slice($businesses, 0, $limit);
    }

    /**
     * @param  Closure(PendingRequest): Response  $request
     *
     * @param-immediately-invoked-callable $request
     */
    private function send(Closure $request): ?Response
    {
        $http = Http::baseUrl(self::config('base_url'))
            ->acceptJson()
            ->asJson()
            ->connectTimeout((int) self::config('connect_timeout'))
            ->timeout((int) self::config('timeout'));

        try {
            return $request($http);
        } catch (ConnectionException) {
            Log::warning('ARES neodpověděl včas.');

            return null;
        }
    }

    /** Do logu jde stav a kód chyby ARES, ne dotaz ani tělo (u OSVČ osobní údaje). */
    private function unexpected(Response $response): Lookup
    {
        $code = $response->json('subKod');
        Log::warning('ARES vrátil nečekanou odpověď.', ['status' => $response->status(), 'code' => is_string($code) ? $code : null]);

        return Lookup::unavailable();
    }

    private static function config(string $key): string
    {
        $value = config("business_register.ares.{$key}");

        return is_scalar($value) ? (string) $value : '';
    }
}
