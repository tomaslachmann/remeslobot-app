<?php

namespace App\Http\Controllers\Devices;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Rejection;
use App\Domain\Users\AccessTokens;
use App\Domain\Users\Actions\SignOutOtherDevice;
use App\Domain\Users\Devices\OwnDevices;
use App\Http\Controllers\Controller;
use App\Http\Middleware\RequireIdempotencyKey;
use App\Http\Requests\Devices\SignOutDeviceRequest;
use App\Http\Responses\ActionFailure;
use App\Support\Tenancy\UserContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class DevicesController extends Controller
{
    /**
     * Zařízení přihlášeného uživatele (#515): platforma, kdy se na něm naposledy přihlásil (`signed_in_at`, na sekundy), poslední
     * použití (`last_used_at`, `null` = zařízení bez přihlášení) a `current` u zařízení, ze kterého požadavek
     * přišel. Jen vlastní zařízení, od nejnovějšího. Nic nezapisuje.
     */
    public function index(Request $request, AccessTokens $tokens): JsonResponse
    {
        $current = $tokens->deviceId((string) $request->bearerToken());

        return response()->json(['devices' => OwnDevices::all($current)]);
    }

    /**
     * Odhlásí jiné zařízení uživatele, typicky ztracený telefon (#515): smaže jeho přihlášení i podpisový klíč.
     *
     * Vždy s podpisem tohoto zařízení: zařízení podepisuje bajty UTF-8 kanonického JSON (RFC 8785)
     * `{"action": "sign_out_device", "device_id", "signed_in_at", "user_id"}`, kde `device_id` je odhlašované
     * zařízení (malými písmeny), `signed_in_at` jeho hodnota ze seznamu a `user_id` přihlášený uživatel; vektor je
     * v `packages/contracts/signatures/device-sign-out.json`. Po novém přihlášení na zařízení starý podpis neplatí.
     * Bez podpisu nebo s neplatným podpisem `rejected_signature`. Zařízení, ze kterého požadavek přišel, touto
     * cestou nejde (`current_device`); to je `DELETE /auth/token`. Zařízení, které už odhlášené je (nebo ho
     * uživatel nemá), nic nezmění a odpověď je `signed_out: false`.
     *
     * @throws Rejection
     */
    public function signOut(SignOutDeviceRequest $request, Actions $actions, AccessTokens $tokens, string $device): JsonResponse
    {
        $action = SignOutOtherDevice::direct(strtolower($device), $request->string('signed_in_at')->value(), $tokens->deviceId((string) $request->bearerToken()));
        $result = $actions->run(Actor::user(UserContext::active()), $action, RequireIdempotencyKey::key($request), $request->signature());
        if (! $result->ok()) {
            throw ActionFailure::rejection($result);
        }

        return response()->json(['signed_out' => $result->data['signed_out'] === true]);
    }
}
