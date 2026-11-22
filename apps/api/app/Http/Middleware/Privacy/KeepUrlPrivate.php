<?php

namespace App\Http\Middleware\Privacy;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Stránky, jejichž URL je oprávnění (odkaz do portálu, ADR 0047): odpověď nejde do cache,
 * prohlížeč adresu nepředá dál (`Referrer-Policy`) a vyhledávač ji neindexuje. Běží na trase před
 * `throttle`, takže hlavičky dostane každá odpověď té URL, i 404, 429 a stránka chyby.
 * `cache.headers` z frameworku na to nestačí: odpovědi jiné než 2xx nechá bez `no-store`.
 */
final class KeepUrlPrivate
{
    public function handle(Request $request, Closure $next): Response
    {
        /** @var Response $response */
        $response = $next($request);
        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set('Referrer-Policy', 'no-referrer');
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');

        return $response;
    }
}
