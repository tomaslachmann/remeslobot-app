<?php

namespace App\Http\Middleware\Internal;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Pustí požadavek na `/internal/phone/*` jen s platným podpisem služby `voice` (#255, kontrakt
 * `packages/contracts/signatures/voice-request.json`): HMAC nad časem, metodou, cestou a syrovým tělem.
 * Pravidla tajemství drží {@see VoiceSecret}.
 */
final class VerifyVoiceSignature
{
    private const int WINDOW_SECONDS = 300;

    public function handle(Request $request, Closure $next): Response
    {
        if (! VoiceSecret::accepts('request_secret', fn (string $secret) => self::refusal($request, $secret))) {
            return response()->json(['code' => 'invalid_signature', 'message' => 'Podpis požadavku neplatí.'], 401);
        }

        /** @var Response */
        return $next($request);
    }

    private static function refusal(Request $request, string $secret): ?string
    {
        $path = $request->getRequestUri();
        // Dotaz kontrakt nemá a podepsaná cesta ho nenese.
        if (str_contains($path, '?')) {
            return 'query';
        }
        $timestamp = (string) $request->header('X-Voice-Timestamp');
        $signature = hash_hmac('sha256', "{$timestamp}\n{$request->getMethod()}\n{$path}\n{$request->getContent()}", $secret);
        if (! hash_equals($signature, (string) $request->header('X-Voice-Signature'))) {
            return 'unverified';
        }

        return ctype_digit($timestamp) && abs(now()->getTimestamp() - (int) $timestamp) <= self::WINDOW_SECONDS ? null : 'expired';
    }
}
