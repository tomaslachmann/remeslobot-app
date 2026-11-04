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
 * (`No query results for model [App\…] 01a1…`, `Server Error`, `Unauthenticated.`). Mění se jen
 * text, tvar těla (`{message}` z kontraktu, #354) zůstává. Technický detail zůstává v logu:
 * neošetřenou výjimku (500) nahlásí framework sám, nenalezený model zapíše {@see logMissing()}.
 * Texty řemeslníkovi tykají (vize v4, #364).
 */
final class GenericErrorMessages
{
    /** Text pro člověka podle stavu odpovědi z výjimky; jiné stavy nesou vlastní text. */
    public const array MESSAGES = [
        401 => 'Přihlášení neplatí. Přihlas se znovu.',
        404 => 'Hledaná věc neexistuje, nebo k ní nemáš přístup.',
        500 => 'Něco se pokazilo na naší straně. Zkus to znovu.',
    ];

    public static function register(Exceptions $exceptions): void
    {
        $exceptions->respond(function (Response $response, Throwable $error): Response {
            self::logMissing($error);

            return self::withGenericMessage($response);
        });
    }

    /**
     * Ostatní pole těla nechá: v ladicím režimu (`APP_DEBUG`) výjimku a trasu, které vývojář
     * potřebuje; v produkci tam žádná nejsou.
     */
    private static function withGenericMessage(Response $response): Response
    {
        $message = self::MESSAGES[$response->getStatusCode()] ?? null;
        if ($message === null || ! $response instanceof JsonResponse) {
            return $response;
        }
        $body = $response->getData(true);

        return $response->setData(['message' => $message] + (is_array($body) ? $body : []));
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
