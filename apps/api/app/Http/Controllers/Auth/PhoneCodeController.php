<?php

namespace App\Http\Controllers\Auth;

use App\Domain\Users\Codes\VerificationCodes;
use App\Domain\Users\Methods\Phone\PhoneCodes;
use App\Domain\Users\SignIn\SignInOrigin;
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
     * jestli číslo patří existujícímu uživateli. `code_length` je počet číslic kódu, podle
     * něj mobil vykreslí políčka.
     */
    public function __invoke(PhoneRequest $request, PhoneCodes $codes): JsonResponse
    {
        try {
            $codes->send($request->string('phone')->value(), new SignInOrigin($request->ip()));
        } catch (SignInRejected $rejected) {
            return SignInError::from($rejected);
        }

        return response()->json(VerificationCodes::terms(), 202);
    }
}
