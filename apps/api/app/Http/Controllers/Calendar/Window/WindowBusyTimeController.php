<?php

namespace App\Http\Controllers\Calendar\Window;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Rejection;
use App\Domain\Appointments\Actions\LeaveWindowFree;
use App\Http\Controllers\Controller;
use App\Http\Middleware\RequireIdempotencyKey;
use App\Http\Requests\Calendar\WindowRequest;
use App\Http\Responses\ActionFailure;
use App\Support\Tenancy\UserContext;
use Illuminate\Http\JsonResponse;

/** „Nech mi volno“ v detailu volného okna (#610): stejný zápis obsazeného času jako Bářin `record_busy_time`, ale jen do okna, které je pořád celé volné ({@see LeaveWindowFree}); jinak 422. */
final class WindowBusyTimeController extends Controller
{
    /**
     * Zapíše celé okno jako obsazený čas přihlášeného člena, bez důvodu; zákazníkům se pak nenabízí. Nic se nepřesouvá
     * ani neruší a nikomu se nic neposílá. Okno leží v jednom dni firmy; už skončené je 422 `busy_time_in_past`,
     * okno, které už celé volné není, 422 `window_not_free`, a okno, u kterého kalendář některý zdroj nezná, 422 `window_unknown`.
     *
     * @response array{busy_time_id: string}
     *
     * @throws Rejection
     */
    public function __invoke(WindowRequest $request, Actions $actions, string $company): JsonResponse
    {
        $user = UserContext::active();
        $result = $actions->run(Actor::tradesman($company, $user), new LeaveWindowFree($user, $request->window()), RequireIdempotencyKey::key($request));
        if (! $result->ok()) {
            throw ActionFailure::rejection($result);
        }

        return response()->json(['busy_time_id' => $result->data['busy_time_id']]);
    }
}
