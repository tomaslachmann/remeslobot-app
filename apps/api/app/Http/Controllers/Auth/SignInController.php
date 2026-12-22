<?php

namespace App\Http\Controllers\Auth;

use App\Domain\Users\Gender\AccountGender;
use App\Domain\Users\SignIn\SignIn;
use App\Domain\Users\SignIn\SignInRejected;
use App\Http\Controllers\Controller;
use App\Http\Requests\SignInRequest;
use App\Http\Responses\SignedIn;
use App\Http\Responses\SignInError;
use Illuminate\Http\JsonResponse;

final class SignInController extends Controller
{
    /**
     * Přihlášení či registrace (telefon s kódem z SMS, Apple, Google).
     *
     * Telefon posílá `phone` a `code` (kód z `/auth/phone/code`), Apple a Google `id_token`.
     * Nový uživatel musí poslat rod (`gender`: `female`, `male`), jinak dostane `gender_required`;
     * přihlášení existujícího uživatele rod nežádá.
     * Nový uživatel s telefonem musí poslat i e-mail (`email`), jinak dostane `email_required`;
     * neplatný e-mail vrátí `invalid_email` ještě před kontrolou souhlasů. E-mailem se
     * nepřihlašuje. Když server žádá ověřený e-mail a `email_proof` chybí, neplatí nebo patří k jinému e-mailu,
     * dostane nový uživatel `email_unverified` (také před kontrolou souhlasů); aplikace pak pošle kód přes
     * `/auth/email/code` a ověří ho přes `/auth/email/confirm`.
     * Musí poslat všechny souhlasy s verzí a otiskem znění, které viděl, a verzi
     * a otisk textů obrazovky registrace (`registration_texts`), jinak dostane `consents_required`.
     * Dokumenty k přečtení, které obrazovka registrace nabídla odkazem (`documents`) a které si
     * uživatel otevřel (`opened_documents`), pošle s verzí a otiskem znění; server zapíše jejich
     * zobrazení a registraci kvůli nim neodmítne.
     * Když znění není aktuální, dostane `consents_outdated` a má ho načíst znovu. Ve všech
     * těchto případech kód z SMS platí dál; registrace založí i firmu s ním jako vlastníkem (201). Po registraci
     * přes Apple či Google chybí telefon (`missing`). Pět špatných kódů zamkne číslo na
     * 15 minut (`locked`, `Retry-After`). Apple a Google posílají i `nonce` z `/auth/nonce`.
     * Zařízení, které patří jinému přihlášenému uživateli, vrací `device_taken`; aplikace pak
     * vygeneruje nové ID zařízení (po odhlášení je zařízení volné).
     *
     * @param  'phone'|'apple'|'google'  $method
     */
    public function __invoke(SignInRequest $request, SignIn $signIn, string $method): JsonResponse
    {
        $name = $request->input('name');
        $email = $request->input('email');
        $gender = $request->enum('gender', AccountGender::class);
        $emailProof = $request->input('email_proof');
        try {
            $result = $signIn->enter($method, $request->credentials(), $request->origin(), $request->device(), $request->consents(), is_string($name) ? $name : null, $gender, is_string($email) ? $email : null, is_string($emailProof) ? $emailProof : null);
        } catch (SignInRejected $rejected) {
            return SignInError::from($rejected);
        }

        return SignedIn::from($result);
    }
}
