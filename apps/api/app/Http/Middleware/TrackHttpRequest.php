<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Ví, zda proces právě vyřizuje HTTP požadavek (#356). Globální middleware na začátku řetězu:
 * výjimku z kontroleru i z dalších middlewarů nahlásí a vykreslí routovací pipeline ještě
 * uvnitř něj, takže hlášení vidí `handling() === true`. Fronta, naplánované příkazy, úlohy po
 * odeslání odpovědi (`app()->terminating`, `defer()`) i streamovaná odpověď běží mimo něj
 * a vidí `false`.
 *
 * Job spuštěný ve stejném procesu během požadavku (připojení fronty `sync`, `dispatchSync`)
 * běží uvnitř něj a vidí `true`, takže jeho odmítnutí se nenahlásí. V produkci dnes žádná
 * taková cesta není (fronta jde přes `database` a workery); kdo ji zavede, musí to vyřešit.
 * V testech ano: `phpunit.xml` nastavuje `QUEUE_CONNECTION=sync`, takže i job odeslaný během
 * požadavku má odmítnutí ztlumená.
 *
 * Singleton (`bootstrap/app.php`): stav musí sdílet middleware i rozhodnutí o hlášení.
 */
final class TrackHttpRequest
{
    private bool $handling = false;

    /** @param  Closure(Request): Response  $next */
    public function handle(Request $request, Closure $next): Response
    {
        $previous = $this->handling;
        $this->handling = true;
        try {
            return $next($request);
        } finally {
            $this->handling = $previous;
        }
    }

    public function handling(): bool
    {
        return $this->handling;
    }
}
