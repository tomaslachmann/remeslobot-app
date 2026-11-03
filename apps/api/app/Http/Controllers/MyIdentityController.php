<?php

namespace App\Http\Controllers;

use App\Domain\Users\SignIn\SignIn;
use App\Domain\Users\SignIn\SignInRejected;
use App\Http\Requests\IdentityRequest;
use App\Http\Responses\SignInError;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

final class MyIdentityController extends Controller
{
    /**
     * Doplní přihlášenému uživateli ověřenou identitu (typicky telefon po registraci přes
     * Apple či Google; kód pošle `/auth/phone/code`). Identita jiného uživatele = `identity_taken`.
     *
     * @param  'phone'|'apple'|'google'  $method
     */
    public function __invoke(IdentityRequest $request, SignIn $signIn, string $method): JsonResponse|Response
    {
        try {
            $signIn->link($method, $request->credentials(), $request->origin());
        } catch (SignInRejected $rejected) {
            return SignInError::from($rejected);
        }

        return response()->noContent();
    }
}
