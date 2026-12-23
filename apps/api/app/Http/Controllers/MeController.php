<?php

namespace App\Http\Controllers;

use App\Domain\Users\Deletion\AccountDeletion;
use App\Domain\Users\Profile;
use App\Http\Resources\CompanyMembershipResource;
use App\Models\User;
use App\Support\Tenancy\UserContext;
use Illuminate\Http\JsonResponse;

final class MeController extends Controller
{
    /**
     * Přihlášený uživatel, co mu chybí (`phone`) a jeho firmy s rolí.
     *
     * `gender` je rod účtu, podle kterého aplikace mluví o tom, kdo čte („schválila jsi“, #992);
     * `null`, dokud ho účet nemá.
     *
     * `erase_at` je u účtu ke smazání (#323) konec lhůty, do kdy jde obnovit; jinak `null`. Účet obnoví karta v rozhovoru
     * (`POST /companies/{company}/account-deletion` ji otevře znovu).
     */
    public function __invoke(): JsonResponse
    {
        $user = User::query()->findOrFail(UserContext::active());

        return response()->json([
            'id' => $user->id,
            'name' => $user->name,
            'gender' => $user->gender,
            'erase_at' => AccountDeletion::own()?->stamp(),
            'missing' => Profile::missing(),
            'companies' => CompanyMembershipResource::collection(Profile::companies()),
        ]);
    }
}
