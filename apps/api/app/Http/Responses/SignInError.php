<?php

namespace App\Http\Responses;

use App\Domain\Users\SignIn\SignInRejected;
use Illuminate\Http\JsonResponse;

/**
 * Odmítnuté přihlášení jako odpověď API: stálý `code`, text pro člověka a u čekání
 * `retry_after` i hlavička `Retry-After` (sekundy).
 */
final class SignInError
{
    public static function from(SignInRejected $rejected): JsonResponse
    {
        $body = ['message' => (string) $rejected->getMessage(), 'code' => $rejected->reasonCode, 'retry_after' => $rejected->retryAfter];

        return match ($rejected->reasonCode) {
            'locked', 'too_soon', 'daily_limit', 'rate_limited' => response()->json($body, 429, ['Retry-After' => (string) $rejected->retryAfter]),
            'identity_taken', 'identity_present', SignInRejected::DEVICE_TAKEN => response()->json($body, 409),
            default => response()->json($body, 422),
        };
    }
}
