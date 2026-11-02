<?php

namespace App\Http\Controllers\Auth;

use App\Domain\Users\AccessTokens;
use App\Http\Controllers\Controller;
use App\Support\Tenancy\UserContext;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

final class SignOutController extends Controller
{
    /**
     * Odhlášení: zneplatní token požadavku a vypne oznámení na jeho zařízení.
     */
    public function __invoke(Request $request, AccessTokens $tokens): Response
    {
        $tokens->revoke(UserContext::active(), (string) $request->bearerToken());

        return response()->noContent();
    }
}
