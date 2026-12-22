<?php

namespace App\Http\Controllers;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Rejection;
use App\Domain\Users\AccessTokens;
use App\Domain\Users\Actions\RegisterDevice;
use App\Domain\Users\Actions\RegisterSigningKey;
use App\Domain\Users\SignIn\SignInRejected;
use App\Http\Middleware\RequireIdempotencyKey;
use App\Http\Requests\DeviceRequest;
use App\Http\Responses\ActionFailure;
use App\Support\Tenancy\UserContext;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final class DeviceController extends Controller
{
    /**
     * Zaregistruje zařízení přihlášeného uživatele, nebo změní jeho platformu a push token.
     *
     * ID zařízení vygeneruje aplikace. Zařízení jiného uživatele = 404. Podpisový klíč zapisuje jen
     * zařízení samo svým tokenem (jinak 404) a jen jednou: jiný klíč je `signing_key_exists`, nový
     * dostane zařízení až po odhlášení a novém přihlášení. Klíč, který není P-256, je `invalid_signing_key`.
     *
     * @throws Rejection
     */
    public function __invoke(DeviceRequest $request, Actions $actions, AccessTokens $tokens, string $device): JsonResponse
    {
        $id = strtolower($device);
        $signingKey = $request->signingPublicKey();
        if ($signingKey !== null && $tokens->deviceId((string) $request->bearerToken()) !== $id) {
            throw new NotFoundHttpException;
        }
        $pushToken = $request->input('push_token');
        $pushToken = is_string($pushToken) ? $pushToken : null;
        $platform = $request->string('platform')->value();
        $result = $actions->run(
            Actor::user(UserContext::active()),
            $signingKey === null ? new RegisterDevice($id, $platform, $pushToken, liveActivity: $request->liveActivity()) : new RegisterSigningKey($id, $platform, $pushToken, $signingKey),
            RequireIdempotencyKey::key($request),
        );
        if (! $result->ok()) {
            throw $result->rejectionCode($result->outcome->value) === SignInRejected::DEVICE_TAKEN ? new NotFoundHttpException : ActionFailure::rejection($result);
        }

        return response()->json(['id' => $id]);
    }
}
