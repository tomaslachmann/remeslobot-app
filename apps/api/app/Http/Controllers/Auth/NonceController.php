<?php

namespace App\Http\Controllers\Auth;

use App\Domain\Users\SignIn\SignInNonces;
use App\Domain\Users\SignInSettings;
use App\Http\Controllers\Controller;
use Dedoc\Scramble\Attributes\Response;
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
    #[Response(429, 'Příliš mnoho požadavků z jedné adresy (`rate_limited`).', type: 'array{message: string, code: string, retry_after: int|null}')]
    public function __invoke(SignInNonces $nonces): JsonResponse
    {
        return response()->json(['nonce' => $nonces->issue(), 'expires_in' => SignInSettings::positive('nonce_seconds')], 201);
    }
}
