<?php

namespace App\Http\Controllers\CustomerPortal;

use App\Domain\Actions\Result;
use App\Domain\CustomerPortal\PortalAppointmentRequests;
use App\Domain\CustomerPortal\PortalLinks;
use App\Support\Time\IsoTimeRange;
use App\Support\Time\TimeRange;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;

/**
 * Kroky s termínem ze stránky portálu (#35): potvrdit, zrušit, přesunout a po uvolnění vybrat nový čas.
 * Portál nemá relaci ani cookie, takže ani CSRF token: oprávnění je token v cestě, dvojí odeslání chytí
 * klíč idempotence ze skrytého pole a souběžnou změnu verze z vykreslené stránky (rozhodnutí
 * orchestrátora 22. 11. 2026). Hotový krok přesměruje zpět na stránku; odmítnutý ji vykreslí znovu
 * s důvodem z akce a novými klíči.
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
            ? $this->page($token, 'Vybraný čas se nepodařilo přečíst. Vyberte ho prosím znovu.')
            : $this->respond($token, $request, fn (string $key, int $version) => $step($key, $version, $during));
    }

    /** @param Closure(string, int): ?Result $step */
    private function respond(string $token, Request $request, Closure $step): Response|RedirectResponse
    {
        $key = $request->string('key')->toString();
        if (! Str::isUuid($key)) {
            return $this->page($token, 'Stránka je zastaralá. Zkuste to prosím znovu.');
        }
        $result = $step('portal:'.$key, $request->integer('version'));
        if ($result === null) {
            return response()->view('portal.invalid', [], 404);
        }

        return $result->ok() ? redirect()->route('portal.show', ['token' => $token], 303) : $this->page($token, $result->reason ?? 'Tenhle krok se nepodařil.');
    }

    private function page(string $token, string $notice): Response
    {
        $page = $this->links->page($token);

        return $page === null ? response()->view('portal.invalid', [], 404) : response()->view('portal.page', ['page' => $page, 'token' => $token, 'notice' => $notice], 409);
    }
}
