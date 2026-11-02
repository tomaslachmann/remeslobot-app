<?php

namespace App\Http\Controllers\Auth;

use App\Domain\Users\Methods\Phone\PhoneCodes;
use App\Domain\Users\Methods\Phone\PhoneNumbers;
use App\Domain\Users\SignIn\SignInRejected;
use App\Http\Controllers\Controller;
use App\Http\Requests\PhoneRequest;
use App\Http\Responses\SignInError;
use Illuminate\Http\JsonResponse;

final class PhoneCodeController extends Controller
{
    /**
     * Pošle kód z SMS pro přihlášení či registraci telefonem.
     *
     * Pro přihlášení i pro doplnění telefonu (`/me/identities/phone`). Odpověď neprozradí,
     * jestli číslo patří existujícímu uživateli.
     */
    public function __invoke(PhoneRequest $request, PhoneCodes $codes): JsonResponse
    {
        try {
            $codes->send(PhoneNumbers::normalize($request->string('phone')->value()));
        } catch (SignInRejected $rejected) {
            return SignInError::from($rejected);
        }

        return response()->json([
            'expires_in' => PhoneCodes::VALID_SECONDS,
            'resend_after' => PhoneCodes::RESEND_SECONDS,
        ], 202);
    }
}
