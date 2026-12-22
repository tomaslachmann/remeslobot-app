<?php

namespace App\Http\Controllers\Calendar\Window;

use App\Domain\Appointments\Calendar\Detail\WindowDetail;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Company\Company;
use App\Http\Controllers\Controller;
use App\Support\Tenancy\UserContext;
use App\Support\Time\IsoTimeRange;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/** Detail volného okna z bloku volna v rozhovoru (#605); jen čtení. */
final class WindowDetailController extends Controller
{
    /**
     * Okno z kalendáře přihlášeného člena, jak ho poslal blok (`starts_at`, `ends_at` s posunem pásma), ověřené znovu.
     *
     * Okno leží v jednom dni firmy. `available` říká, jestli je zbytek okna od teď pořád celý volný (minulé okno ne),
     * `offered_to_customers`, jestli by v něm parťák zákazníkovi nabídl zaměření; obojí je `null`, když to kalendář
     * neví (nenapojený zdroj, kalendář bez nastavení). `proposals` jsou čekající termíny člena, které do okna
     * zasahují. Nic se nedrží ani nenabízí.
     *
     * @response array{starts_at: string, ends_at: string, available: bool|null, offered_to_customers: bool|null, proposals: list<array{appointment_id: string, state: AppointmentState, job: string, customer: string|null, start: string, end: string}>}
     */
    public function __invoke(Request $request, WindowDetail $detail, string $company): JsonResponse
    {
        $fields = $request->validate([
            'starts_at' => ['required', 'string', 'date_format:'.DATE_ATOM],
            'ends_at' => ['required', 'string', 'date_format:'.DATE_ATOM],
        ]);
        $window = IsoTimeRange::fromFields($fields);
        if ($window === null || ! Company::current()->dayOf($window->start)->contains($window)) {
            throw ValidationException::withMessages(['ends_at' => 'Okno musí skončit po svém začátku a ležet v jednom dni.']);
        }

        return response()->json($detail->of(UserContext::active(), $window))->header('Cache-Control', 'private, no-store');
    }
}
