<?php

namespace App\Http\Responses;

use App\Domain\Users\SignIn\SignInResult;
use Illuminate\Http\JsonResponse;

/**
 * Úspěšné přihlášení: token pro hlavičku `Authorization: Bearer`, ukáže se jen teď.
 * Registrace nového uživatele vrací 201, přihlášení existujícího 200.
 */
final class SignedIn
{
    public static function from(SignInResult $result): JsonResponse
    {
        $body = [
            'token' => $result->token,
            'user_id' => $result->userId,
            'registered' => $result->registered,
            'missing' => $result->missing,
        ];

        return $result->registered ? response()->json($body, 201) : response()->json($body);
    }
}
