<?php

namespace App\Http\Controllers\Account;

use App\Domain\Actions\Actor;
use App\Domain\Actions\Rejection;
use App\Domain\Proposals\Commands\AccountDeletion\AccountDeletionCards;
use App\Http\Controllers\Controller;
use App\Http\Middleware\RequireIdempotencyKey;
use App\Support\Tenancy\UserContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Řádek „Smazat účet“ v Účtu (#323, #1628). */
final class AccountDeletionController extends Controller
{
    /**
     * Otevře v rozhovoru kartu o smazání účtu, stejnou jako od Báry; nic nemaže.
     *
     * `proposal_id` je karta „Smazat účet?“ (souhlas s podpisem), u účtu, který už ke smazání je, karta „Obnovit
     * účet?“ (bez podpisu); když taková karta už čeká, vrátí se ta. `null` znamená, že se napřed připravují data ke stažení
     * a karta přijde do rozhovoru, až budou hotová: s `with_export`, nebo když export firmy už běží. Po lhůtě je odpověď
     * `account_restore_too_late`.
     *
     * @throws Rejection
     */
    public function __invoke(Request $request, AccountDeletionCards $cards, string $company): JsonResponse
    {
        $request->validate(['with_export' => ['required', 'boolean']]);
        $companyId = strtolower($company);
        $userId = UserContext::active();
        $key = RequireIdempotencyKey::key($request);
        $waits = $cards->waitsForExport(Actor::tradesman($companyId, $userId), $companyId, $userId, $request->boolean('with_export'), $key);

        return response()->json(['proposal_id' => $waits ? null : $cards->raise($companyId, $userId, $key)]);
    }
}
