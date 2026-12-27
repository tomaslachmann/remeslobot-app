<?php

namespace App\Http\Middleware\Internal;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Pustí požadavek dál jen službě `voice` s jejím sdíleným tajemstvím (#2446); token telefonu neopravňuje.
 * Pravidla tajemství drží {@see VoiceSecret}.
 */
final class VerifyVoiceService
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! VoiceSecret::accepts('spend_secret', fn (string $secret) => hash_equals($secret, (string) $request->bearerToken()) ? null : 'unverified')) {
            return response()->noContent(401);
        }

        /** @var Response */
        return $next($request);
    }
}
