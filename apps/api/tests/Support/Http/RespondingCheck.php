<?php

namespace Tests\Support\Http;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Ověřovací middleware, který požadavek odmítne odpovědí místo výjimky. */
final class RespondingCheck
{
    public function handle(Request $request, Closure $next): Response
    {
        return response()->json(['message' => 'Odmítnuto odpovědí.'], 404);
    }
}
