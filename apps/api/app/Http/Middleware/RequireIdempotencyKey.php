<?php

namespace App\Http\Middleware;

use App\Domain\Actions\Actions;
use App\Http\Middleware\Rejections\RejectingMiddleware;
use App\Http\OpenApi\IdempotencyKeyHeader;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use LogicException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Idempotenční klíč požadavku z telefonu (ADR 0043, #170) pro zápisové endpointy: hlavička
 * `Idempotency-Key` s UUIDv7, které telefon drží přes opakování téže akce. Middleware klíč
 * jen ověří a předá kontroleru ({@see self::key()}); kontroler ho dá `Actions::run`, který
 * opakovaný příkaz se stejným klíčem neprovede znovu a vrátí uložený výsledek (ADR 0035, 0038).
 * Bez platného klíče je požadavek 422. Kontrakt hlavičku popíše u každé routy za tímto
 * middlewarem ({@see IdempotencyKeyHeader}).
 */
final class RequireIdempotencyKey implements RejectingMiddleware
{
    public const string HEADER = 'Idempotency-Key';

    private const string ATTRIBUTE = 'idempotency_key';

    public static function rejections(): array
    {
        return [ValidationException::class];
    }

    /**
     * Ověřený klíč požadavku pro {@see Actions::run()}, malými písmeny.
     */
    public static function key(Request $request): string
    {
        $key = $request->attributes->get(self::ATTRIBUTE);

        return is_string($key) ? $key : throw new LogicException('Klíč požadavku ověřuje middleware idempotent.');
    }

    /** Prošel požadavek tímto middlewarem, tedy nese ověřený klíč z telefonu? */
    public static function has(Request $request): bool
    {
        return is_string($request->attributes->get(self::ATTRIBUTE));
    }

    public function handle(Request $request, Closure $next): Response
    {
        $header = [self::HEADER => $request->header(self::HEADER)];
        Validator::make($header, [self::HEADER => ['required', 'string', 'uuid:7']])->validate();
        $request->attributes->set(self::ATTRIBUTE, strtolower((string) $header[self::HEADER]));

        /** @var Response */
        return $next($request);
    }
}
