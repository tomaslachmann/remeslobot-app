<?php

namespace App\Http\Controllers\Auth;

use App\Domain\Users\Methods\Phone\PhoneCodes;
use App\Domain\Users\Methods\Phone\PhoneNumbers;
use App\Domain\Users\SignIn\SignInOrigin;
use App\Domain\Users\SignIn\SignInRejected;
use App\Domain\Users\SignInSettings;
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
     * jestli číslo patří existujícímu uživateli. `code_length` je počet číslic kódu, podle
     * něj mobil vykreslí políčka.
     */
    public function __invoke(PhoneRequest $request, PhoneCodes $codes): JsonResponse
    {
        try {
            $codes->send(PhoneNumbers::normalize($request->string('phone')->value()), new SignInOrigin($request->ip()));
        } catch (SignInRejected $rejected) {
            return SignInError::from($rejected);
        }

        return response()->json([
            'code_length' => SignInSettings::positive('code.digits'),
            'expires_in' => SignInSettings::positive('code.valid_seconds'),
            'resend_after' => SignInSettings::positive('code.resend_seconds'),
        ], 202);
    }
}
