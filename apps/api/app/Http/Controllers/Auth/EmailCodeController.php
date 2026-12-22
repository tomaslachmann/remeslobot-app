<?php

namespace App\Http\Controllers\Auth;

use App\Domain\Users\Codes\Channels\Email\EmailCodeChannel;
use App\Domain\Users\Codes\VerificationCodes;
use App\Domain\Users\SignIn\SignInNonces;
use App\Domain\Users\SignIn\SignInOrigin;
use App\Domain\Users\SignIn\SignInRejected;
use App\Domain\Users\SignInSettings;
use App\Http\Controllers\Controller;
use App\Http\Responses\SignInError;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class EmailCodeController extends Controller
{
    /** Jméno pole pro člověka; ve sdíleném překladu e-mail není. */
    private const array ATTRIBUTES = ['email' => 'e-mail'];

    /**
     * Pošle kód k ověření e-mailu při registraci.
     *
     * Platnost, odstup a zámky jsou stejné jako u kódu z SMS. Odpověď neprozradí, jestli e-mail
     * patří existujícímu účtu. Když kód jistě neodešel, vrátí `code_not_sent` a nový jde poslat hned.
     */
    public function send(Request $request, VerificationCodes $codes): JsonResponse
    {
        $request->validate(['email' => ['required', 'string', 'max:254']], [], self::ATTRIBUTES);
        try {
            $codes->send(EmailCodeChannel::NAME, $request->string('email')->value(), new SignInOrigin($request->ip()));
        } catch (SignInRejected $rejected) {
            return SignInError::from($rejected);
        }

        return response()->json(VerificationCodes::terms(), 202);
    }

    /**
     * Ověří kód z e-mailu a vydá jednorázový doklad o ověření.
     *
     * Doklad `email_proof` platí jednou, krátce (`expires_in`) a jen pro tento e-mail. Registrace ho zatím
     * nežádá.
     */
    public function confirm(Request $request, VerificationCodes $codes, SignInNonces $nonces): JsonResponse
    {
        $request->validate(['email' => ['required', 'string', 'max:254'], 'code' => ['required', 'string', 'max:16']], [], self::ATTRIBUTES);
        try {
            // TODO(#210): díl C doklad spotřebuje v registraci přes SignInNonces::consume se stejným e-mailem (`AccountEmail`).
            $proof = $codes->verify(
                EmailCodeChannel::NAME,
                $request->string('email')->value(),
                $request->string('code')->value(),
                new SignInOrigin($request->ip()),
                fn (string $email): string => $nonces->issue($email),
            );
        } catch (SignInRejected $rejected) {
            return SignInError::from($rejected);
        }

        return response()->json(['email_proof' => $proof, 'expires_in' => SignInSettings::positive('nonce_seconds')]);
    }
}
