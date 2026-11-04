<?php

namespace App\Http\Controllers;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Users\Actions\RegisterDevice;
use App\Http\Middleware\RequireIdempotencyKey;
use App\Http\Requests\DeviceRequest;
use App\Support\Tenancy\UserContext;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final class DeviceController extends Controller
{
    /**
     * Zaregistruje zařízení přihlášeného uživatele, nebo změní jeho platformu a push token.
     *
     * ID zařízení vygeneruje aplikace. Zařízení jiného uživatele = 404.
     */
    public function __invoke(DeviceRequest $request, Actions $actions, string $device): JsonResponse
    {
        $pushToken = $request->input('push_token');
        $result = $actions->run(Actor::user(UserContext::active()), new RegisterDevice(
            strtolower($device), $request->string('platform')->value(), is_string($pushToken) ? $pushToken : null,
        ), RequireIdempotencyKey::key($request));
        if (! $result->ok()) {
            throw new NotFoundHttpException;
        }

        return response()->json(['id' => strtolower($device)]);
    }
}
