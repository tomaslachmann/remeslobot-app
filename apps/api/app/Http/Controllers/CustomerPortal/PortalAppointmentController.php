<?php

namespace App\Http\Controllers\CustomerPortal;

use App\Domain\Actions\IdempotencyKeyConflict;
use App\Domain\Actions\Outcome;
use App\Domain\Actions\Result;
use App\Domain\CustomerPortal\Appointments\PortalAppointmentRequests;
use App\Domain\CustomerPortal\PortalLinks;
use App\Support\Time\IsoTimeRange;
use App\Support\Time\TimeRange;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Str;

/**
 * Kroky s termínem ze stránky portálu (#35): potvrdit, zrušit, přesunout a po uvolnění vybrat nový čas.
 * Portál nemá relaci ani cookie, takže ani CSRF token: oprávnění je token v cestě, dvojí odeslání chytí
 * klíč idempotence ze skrytého pole a souběžnou změnu verze z vykreslené stránky (rozhodnutí
 * orchestrátora 22. 11. 2026, ADR 0047). Hotový krok přesměruje zpět na stránku; neprovedený ji vykreslí
 * znovu s textem pro zákazníka podle kódu odmítnutí (`lang/cs/portal.php`), nikdy s důvodem akce psaným
 * pro parťáka nebo řemeslníka: konflikt verze 409, odmítnutí a nečitelný vstup 422 (jako `ActionFailure`).
 *
 * TODO(#35): token je zatím v `action` formulářů; navazující PR posílá kroky bez `action` na `/p/{token}`.
 */
final readonly class PortalAppointmentController
{
    public function __construct(private PortalAppointmentRequests $requests, private PortalLinks $links) {}

    public function confirm(Request $request, string $token, string $appointment): Response|RedirectResponse
    {
        return $this->respond($token, $request, fn (string $key, int $version) => $this->requests->confirm($token, $appointment, $version, $key));
    }

    public function cancel(Request $request, string $token, string $appointment): Response|RedirectResponse
    {
        return $this->respond($token, $request, fn (string $key, int $version) => $this->requests->cancel($token, $appointment, $version, $key));
    }

    public function move(Request $request, string $token, string $appointment): Response|RedirectResponse
    {
        return $this->respondAt($token, $request, fn (string $key, int $version, TimeRange $during) => $this->requests->move($token, $appointment, $version, $during, $key));
    }

    public function pick(Request $request, string $token, string $appointment): Response|RedirectResponse
    {
        return $this->respondAt($token, $request, fn (string $key, int $version, TimeRange $during) => $this->requests->pick($token, $appointment, $during, $key));
    }

    /** @param Closure(string, int, TimeRange): ?Result $step */
    private function respondAt(string $token, Request $request, Closure $step): Response|RedirectResponse
    {
        $during = IsoTimeRange::fromFields($request->only(['starts_at', 'ends_at']));

        return $during === null
            ? $this->page($token, 'invalid_times', 422)
            : $this->respond($token, $request, fn (string $key, int $version) => $step($key, $version, $during));
    }

    /** @param Closure(string, int): ?Result $step */
    private function respond(string $token, Request $request, Closure $step): Response|RedirectResponse
    {
        $key = $request->string('key')->toString();
        if (! Str::isUuid($key)) {
            return $this->page($token, 'stale_page', 422);
        }
        try {
            $result = $step('portal:'.$key, $request->integer('version'));
        } catch (IdempotencyKeyConflict) {
            // Klíč už nese jiný krok nebo se týž právě provádí (formulář odeslaný z jiné, starší stránky).
            return $this->page($token, 'stale_page', 422);
        }
        if ($result === null) {
            return response()->view('portal.invalid', [], 404);
        }
        if ($result->ok()) {
            return redirect()->route('portal.show', ['token' => $token], 303);
        }

        return $result->outcome === Outcome::Conflict ? $this->page($token, 'conflict', 409) : $this->page($token, $result->rejectionCode($result->outcome->value), 422);
    }

    /** Stránka znovu s textem odmítnutí pro zákazníka podle kódu, neznámý kód obecným textem. */
    private function page(string $token, string $code, int $status): Response
    {
        $page = $this->links->page($token);
        $notice = 'portal.rejection.'.$code;

        return $page === null
            ? response()->view('portal.invalid', [], 404)
            : response()->view('portal.page', ['page' => $page, 'token' => $token, 'notice' => __(Lang::has($notice) ? $notice : 'portal.rejection.default')], $status);
    }
}
