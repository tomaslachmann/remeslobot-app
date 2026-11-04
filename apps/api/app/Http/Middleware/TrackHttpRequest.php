<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Ví, zda proces právě vyřizuje HTTP požadavek (#356). Globální middleware na začátku řetězu:
 * výjimku z kontroleru i z dalších middlewarů nahlásí a vykreslí routovací pipeline ještě
 * uvnitř něj, takže hlášení vidí `handling() === true`. Fronta, naplánované příkazy, úlohy po
 * odeslání odpovědi i streamovaná odpověď běží mimo něj a vidí `false`.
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
