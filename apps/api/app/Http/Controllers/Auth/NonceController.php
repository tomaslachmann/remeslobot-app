<?php

namespace App\Http\Controllers\Auth;

use App\Domain\Users\SignIn\SignInNonces;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;

final class NonceController extends Controller
{
    /**
     * Jednorázový nonce pro přihlášení přes Apple nebo Google.
     *
     * Aplikace ho předá poskytovateli (Apple jeho SHA-256 v hex, Google beze změny) a pak ho
     * pošle spolu s ID tokenem na `/auth/{method}`. Platí jednou a krátce (`expires_in`).
     */
    public function __invoke(SignInNonces $nonces): JsonResponse
    {
        $seconds = config('sign_in.nonce_seconds');

        return response()->json(['nonce' => $nonces->issue(), 'expires_in' => is_numeric($seconds) ? (int) $seconds : 600], 201);
    }
}
