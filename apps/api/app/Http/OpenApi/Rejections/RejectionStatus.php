<?php

namespace App\Http\OpenApi\Rejections;

use Dedoc\Scramble\Support\Generator\Reference;
use Dedoc\Scramble\Support\Generator\Response;
use Dedoc\Scramble\Support\RouteInfo;

/**
 * Stav HTTP, kterým API vrací odmítnutí (`Rejection`): 409, 422 nebo 429. Modul říká, kdy
 * endpoint tímto stavem odmítá, i když Scramble tělo odmítnutí z kódu neodvodil, a jak
 * výslednou odpověď v kontraktu popsat.
 */
interface RejectionStatus
{
    public function code(): int;

    /** Odmítá endpoint tímto stavem, i když mezi odvozenými odpověďmi odmítnutí není? */
    public function rejects(RouteInfo $route): bool;

    /** Odpověď do kontraktu; `$merged` má sloučené odvozené varianty těla včetně `Rejection`. */
    public function respond(Response $merged, RejectionSchemas $schemas): Response|Reference;
}
