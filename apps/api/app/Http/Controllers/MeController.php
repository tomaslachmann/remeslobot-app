<?php

namespace App\Http\Controllers;

use App\Domain\Users\Profile;
use App\Http\Resources\CompanyMembershipResource;
use App\Models\User;
use App\Support\Tenancy\UserContext;
use Illuminate\Http\JsonResponse;

final class MeController extends Controller
{
    /**
     * Přihlášený uživatel, co mu chybí (`phone`) a jeho firmy s rolí.
     */
    public function __invoke(): JsonResponse
    {
        $user = User::query()->findOrFail(UserContext::active());

        return response()->json([
            'id' => $user->id,
            'name' => $user->name,
            'missing' => Profile::missing(),
            'companies' => CompanyMembershipResource::collection(Profile::companies()),
        ]);
    }
}
