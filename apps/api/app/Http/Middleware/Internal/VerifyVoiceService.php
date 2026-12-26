<?php

namespace App\Http\Middleware\Internal;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * Pustí požadavek dál jen službě `voice` s jejím sdíleným tajemstvím (#2446); token telefonu neopravňuje.
 * Bez nastaveného tajemství neprojde nikdo. Každé odmítnutí je `warning` v logu.
 */
final class VerifyVoiceService
{
    private const int MIN_SECRET_LENGTH = 32;

    public function handle(Request $request, Closure $next): Response
    {
        $secret = config('services.voice.spend_secret');
        $configured = is_string($secret) && strlen(trim($secret)) >= self::MIN_SECRET_LENGTH;
        if (! $configured || ! hash_equals($secret, (string) $request->bearerToken())) {
            Log::warning('Požadavek služby voice odmítnut.', ['reason' => $configured ? 'unverified' : 'not_configured']);

            return response()->noContent(401);
        }

        /** @var Response */
        return $next($request);
    }
}
