<?php

namespace App\Http\Controllers\Auth;

use App\Domain\Users\SignIn\SignInNonces;
use App\Domain\Users\SignInSettings;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;

final class NonceController extends Controller
{
    /**
     * Jednorázový nonce pro přihlášení přes Apple nebo Google.
     *
     * Aplikace předá poskytovateli (Apple i Google) jeho SHA-256 v hex, takže ID token nese jen
     * otisk; surový nonce pak pošle spolu s ID tokenem na `/auth/{method}`. To je požadavek
     * našeho kontraktu, ne poskytovatelů. Platí jednou a krátce (`expires_in`).
     */
    public function __invoke(SignInNonces $nonces): JsonResponse
    {
        return response()->json(['nonce' => $nonces->issue(), 'expires_in' => SignInSettings::positive('nonce_seconds')], 201);
    }
}
