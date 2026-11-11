<?php

namespace App\Http\Middleware\Input;

use App\Domain\Actions\Rejection;
use App\Http\Middleware\Rejections\RejectingMiddleware;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Hranice vstupu API (#920): text s neplatným UTF-8 v dotazu nebo v těle požadavku se odmítne
 * jako chyba klienta (422 s kódem), dřív než dojde k middlewaru routy a ke kontroleru. Dál by
 * spadl až při kódování do JSON (500), nebo by se tělo JSON tiše četlo jako prázdné.
 *
 * Kontroluje klíče i hodnoty dotazu a těla formuláře, i ve vnořených polích, a u JSON celé tělo,
 * jak přišlo. Hlavičky ani soubory nekontroluje; cestu odmítne už framework (400,
 * `ValidatePathEncoding`).
 */
final class RequireValidUtf8 implements RejectingMiddleware
{
    public const string CODE = 'invalid_utf8';

    public const string MESSAGE = 'Požadavek obsahuje poškozený text, server ho nepřečetl. Aktualizuj aplikaci a zkus to znovu.';

    public static function rejections(): array
    {
        return [Rejection::class];
    }

    /** @throws Rejection text s neplatným UTF-8 */
    public function handle(Request $request, Closure $next): Response
    {
        $input = [$request->query->all(), $request->request->all(), $request->isJson() ? $request->getContent() : ''];
        if (! self::valid($input)) {
            throw new Rejection(self::CODE, self::MESSAGE);
        }

        /** @var Response */
        return $next($request);
    }

    /** @param  array<mixed>  $input */
    private static function valid(array $input): bool
    {
        foreach ($input as $key => $value) {
            $valid = (! is_string($key) || mb_check_encoding($key, 'UTF-8'))
                && (is_array($value) ? self::valid($value) : ! is_string($value) || mb_check_encoding($value, 'UTF-8'));
            if (! $valid) {
                return false;
            }
        }

        return true;
    }
}
