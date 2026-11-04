<?php

namespace App\Http\Middleware;

use App\Domain\Actions\Actions;
use App\Http\Middleware\Idempotency\VerifiedKey;
use App\Http\Middleware\Rejections\RejectingMiddleware;
use App\Http\OpenApi\IdempotencyKeyHeader;
use App\Http\Routing\RouteMiddleware;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use LogicException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Idempotenční klíč požadavku z telefonu (ADR 0043, #170) pro zápisové endpointy: hlavička
 * `Idempotency-Key` s UUIDv7, které telefon drží přes opakování téže akce. Middleware klíč
 * jen ověří a předá kontroleru ({@see self::key()}); kontroler ho dá `Actions::run`, který
 * opakovaný příkaz se stejným klíčem neprovede znovu a vrátí uložený výsledek (ADR 0035, 0038).
 * Bez platného klíče je požadavek 422. Úspěšná odpověď, jejíž kontroler klíč nevzal, je chyba
 * kódu (500): kontrakt by sliboval ochranu, kterou zápis nemá (#414). Kontrakt hlavičku popíše
 * u každé routy za tímto middlewarem ({@see IdempotencyKeyHeader}).
 */
final class RequireIdempotencyKey implements RejectingMiddleware
{
    public const string HEADER = 'Idempotency-Key';

    private const string ATTRIBUTE = 'idempotency_key';

    public static function rejections(): array
    {
        return [ValidationException::class];
    }

    /** Je routa za tímto middlewarem, ať je zapsané jakkoli (alias, třída, skupina)? */
    public static function guards(Route $route): bool
    {
        return in_array(self::class, array_column(RouteMiddleware::of($route), 'class'), true);
    }

    /**
     * Ověřený klíč požadavku pro {@see Actions::run()}, malými písmeny. Volat ho smí jen kód, který
     * klíč do `Actions::run` opravdu předá: middleware pak ví, že zápis je chráněný. U streamované
     * odpovědi musí klíč převzít před vrácením odpovědi, ne až v callbacku streamu.
     */
    public static function key(Request $request): string
    {
        $key = $request->attributes->get(self::ATTRIBUTE);

        return $key instanceof VerifiedKey ? $key->take() : throw new LogicException('Klíč požadavku ověřuje middleware idempotent.');
    }

    /** Prošel požadavek tímto middlewarem, tedy nese ověřený klíč z telefonu? */
    public static function has(Request $request): bool
    {
        return $request->attributes->get(self::ATTRIBUTE) instanceof VerifiedKey;
    }

    public function handle(Request $request, Closure $next): Response
    {
        $header = [self::HEADER => $request->header(self::HEADER)];
        Validator::make($header, [self::HEADER => ['required', 'string', 'uuid:7']])->validate();
        $key = new VerifiedKey(strtolower((string) $header[self::HEADER]));
        $request->attributes->set(self::ATTRIBUTE, $key);

        /** @var Response $response */
        $response = $next($request);
        // Odmítnutí před zápisem (validace, cizí firma, chybějící role) klíč nepotřebuje.
        if ($response->isSuccessful() && ! $key->taken()) {
            throw new LogicException("Routa {$request->method()} {$request->path()} za middlewarem idempotent odpověděla úspěchem, ale klíč požadavku nepředala Actions::run.");
        }

        return $response;
    }
}
