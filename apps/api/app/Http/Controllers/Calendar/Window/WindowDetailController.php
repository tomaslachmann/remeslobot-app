<?php

namespace App\Http\Controllers\Calendar\Window;

use App\Domain\Appointments\Calendar\Detail\WindowDetail;
use App\Domain\Calendar\AppointmentState;
use App\Http\Controllers\Controller;
use App\Http\Requests\Calendar\WindowRequest;
use App\Support\Tenancy\UserContext;
use Illuminate\Http\JsonResponse;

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
    public function __invoke(WindowRequest $request, WindowDetail $detail, string $company): JsonResponse
    {
        return response()->json($detail->of(UserContext::active(), $request->window()))->header('Cache-Control', 'private, no-store');
    }
}
