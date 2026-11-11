<?php

namespace App\Http\Responses;

use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Obecné české texty chyb, které vykreslí framework (#365): mobil ukáže řemeslníkovi každou
 * neprázdnou `message`, takže v ní nesmí být anglický text frameworku, název PHP třídy ani ID
 * (`No query results for model [App\…] 01a1…`, `Server Error`, `Unauthenticated.`), ani cesta routy
 * (`The GET method is not supported for route api/…`, #371). Mění se jen text, tvar těla
 * (`{message}` z kontraktu, #354) i hlavičky (`Allow` u 405, `Retry-After` u 503 z `artisan down
 * --retry`) zůstávají. Technický detail zůstává v logu:
 * neošetřenou výjimku (500) nahlásí framework sám, nenalezený model zapíše {@see logMissing()}.
 * Texty řemeslníkovi tykají (vize v4, #364).
 *
 * Text se přepíše vždy, i u `abort(404, '…')` nebo `new NotFoundHttpException('…')` z našeho
 * kódu: framework posílá svoje texty (třídu modelu a ID z `ModelNotFoundException`, cestu
 * neznámé routy) touž výjimkou, takže záměrný text od nich nejde spolehlivě odlišit. Vlastní
 * text 404 patří do odpovědi kontroleru nebo do `Rejection`, ne do `abort` (moje rozhodnutí,
 * implementace).
 *
 * 400 dnes vrací jen framework pro cestu s neplatným UTF-8 (`ValidatePathEncoding`, „Malformed
 * URL.“); dotaz a tělo hlídá hranice vstupu API (`RequireValidUtf8`, #920).
 *
 * Stejně 503: text platí pro každou 503 z výjimky, nejen z údržby (`artisan down`), protože
 * jinou 503 dnes server nevrací a vlastní text patří do `Rejection` (moje rozhodnutí, #371).
 * Údržba s `--render` nebo `--redirect` výjimku nevyhodí a pošle HTML nebo přesměrování každému
 * požadavku bez `Accept: application/json`. Klient z kontraktu (`createApiClient` v
 * `packages/contracts`, tedy i mobil) tu hlavičku posílá u každého požadavku (#382), takže text
 * údržby dostane i tehdy. Stahovat API jen `artisan down [--retry]` zůstává doporučení (#119):
 * chrání klienty mimo kontrakt.
 */
final class GenericErrorMessages
{
    /**
     * Text pro člověka podle stavu odpovědi z výjimky; jiné stavy nesou vlastní text.
     * Text 500 je stejný jako `SERVER_FAILURE_MESSAGE` v `apps/mobile/src/api/rejection.ts`
     * (500 bez těla, 502 z proxy): kdo mění jeden, mění oba.
     */
    public const array MESSAGES = [
        400 => 'Adresa požadavku je poškozená. Aktualizuj aplikaci a zkus to znovu.',
        401 => 'Přihlášení už neplatí. Přihlas se znovu.',
        404 => 'Hledaná věc neexistuje, nebo k ní nemáš přístup.',
        405 => 'Tuhle akci server nezná. Aktualizuj aplikaci a zkus to znovu.',
        500 => 'Něco se pokazilo na naší straně. Zkus to znovu.',
        503 => 'Probíhá údržba. Zkus to za pár minut znovu.',
    ];

    public static function register(Exceptions $exceptions): void
    {
        $exceptions->respond(function (Response $response, Throwable $error): Response {
            self::logMissing($error);

            return self::withGenericMessage($response);
        });
    }

    /**
     * V produkci je tělo přesně `{message}`. V ladicím režimu (`APP_DEBUG`) nechá výjimku a trasu
     * a původní text výjimky dá do `exception_message`, protože právě ten vývojář potřebuje.
     * HTML a jiné odpovědi než JSON nechá, jak jsou.
     */
    private static function withGenericMessage(Response $response): Response
    {
        $message = self::MESSAGES[$response->getStatusCode()] ?? null;
        if ($message === null || ! $response instanceof JsonResponse) {
            return $response;
        }
        $body = $response->getData(true);
        if (! config()->boolean('app.debug') || ! is_array($body)) {
            return $response->setData(['message' => $message]);
        }

        return $response->setData(['message' => $message, 'exception_message' => $body['message'] ?? null] + $body);
    }

    /**
     * Nenalezený model framework nehlásí a klient se o něm nic nedozví, proto třída a klíč
     * jdou do logu jako `info`: není to chyba aplikace (cizí nebo smazané ID), jen stopa.
     * Framework z něj před vykreslením udělá 404 s původní výjimkou jako `previous`.
     */
    private static function logMissing(Throwable $error): void
    {
        $missing = $error->getPrevious();
        if ($missing instanceof ModelNotFoundException) {
            Log::info('Záznam nenalezen, klient dostal obecnou 404.', [
                'detail' => $missing->getMessage(),
                'model' => $missing->getModel(),
                'ids' => $missing->getIds(),
            ]);
        }
    }
}
