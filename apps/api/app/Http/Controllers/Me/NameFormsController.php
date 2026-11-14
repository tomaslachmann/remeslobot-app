<?php

namespace App\Http\Controllers\Me;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Rejection;
use App\Domain\Users\Actions\CorrectAccountNameForms;
use App\Http\Controllers\Controller;
use App\Http\Middleware\RequireIdempotencyKey;
use App\Http\Requests\Me\NameFormsRequest;
use App\Http\Responses\ActionFailure;
use App\Models\User;
use App\Support\Tenancy\UserContext;
use Illuminate\Http\JsonResponse;

final class NameFormsController extends Controller
{
    /**
     * Jak se o přihlášeném uživateli mluví: krátké jméno, iniciála a pády krátkého jména (#1060).
     *
     * Návrh dělá model na pozadí po vstupu do firmy; do té doby, a když model selhal, je
     * `short_name`, `initial` i `name_forms` `null` a řemeslník je může doplnit stejným
     * `PUT /me/name-forms`. `name` je jméno účtu tak, jak ho zapsal.
     */
    public function show(): JsonResponse
    {
        $user = User::query()->findOrFail(UserContext::active());

        return response()->json([
            'name' => $user->name,
            'short_name' => $user->short_name,
            'initial' => $user->initial,
            'name_forms' => $user->name_forms,
        ]);
    }

    /**
     * Opraví tvary jména, které navrhl model (#1060).
     *
     * Pošle `short_name`, `initial` a `name_forms`
     * (`genitive`, `dative`, `accusative`, `instrumental`), tedy to, co vrací `GET` bez `name`. Neúplná nebo moc dlouhá hodnota je
     * chyba ověření (422), hodnota s řídicím znakem odmítnutí `invalid_name_forms` a účet bez
     * jména `name_required`. Opravu model už nepřepíše. Vrací aktuální tvary jako `GET /me/name-forms`.
     *
     * @throws Rejection
     */
    public function update(NameFormsRequest $request, Actions $actions): JsonResponse
    {
        $result = $actions->run(Actor::user(UserContext::active()), new CorrectAccountNameForms($request->forms()), RequireIdempotencyKey::key($request));
        if (! $result->ok()) {
            throw ActionFailure::rejection($result);
        }

        return $this->show();
    }
}
