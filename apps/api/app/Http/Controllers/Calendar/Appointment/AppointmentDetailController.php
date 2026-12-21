<?php

namespace App\Http\Controllers\Calendar\Appointment;

use App\Domain\Appointments\Calendar\Detail\AppointmentDetail;
use App\Domain\Appointments\Proposer;
use App\Domain\Calendar\AppointmentKind;
use App\Domain\Calendar\AppointmentState;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** Detail termínu po klepnutí na kalendář v rozhovoru (#605); jen čtení. */
final class AppointmentDetailController extends Controller
{
    /**
     * Termín firmy v jakémkoli stavu, i zrušený, s tím, co karta ukáže nad blokem.
     *
     * Časy jsou s posunem pásma firmy. `state` říká, na koho termín čeká (`awaiting_tradesman`, `awaiting_customer`),
     * `proposed_by` kdo čas navrhl a `hold_expires_at` do kdy čekání platí. `job.source` je kanál, odkud zakázka
     * přišla (`manual` = zadaná ručně). Zákazník nese adresu záznamu v Šuplíku a kontakty (`identifiers`) v zápisu
     * pro čtení, od prvního; bez kontaktu je seznam prázdný. Poznámky jsou ze zápisu poptávky (`enquiry_note` část
     * pro zákazníka, `company_note` zápis firmy), `materials` otevřené záznamy Zápisníku u zakázky, `quote`
     * nejnovější odeslaná nabídka. `visit` má jen proběhlá návštěva (domluvený termín, jehož část už skončila):
     * vystavené faktury zakázky a počet fotek zakázky. Termín jiné firmy nebo neexistující je 404.
     *
     * @response array{id: string, kind: AppointmentKind, state: AppointmentState, parts: list<array{starts_at: string, ends_at: string}>, proposed_by: Proposer, hold_expires_at: string|null, replaces_appointment_id: string|null, job: array{address: string, title: string, source: string, job_site_address: string|null}, customer: array{address: string, name: string|null, initial: string|null, identifiers: list<array{type: string, value: string}>}|null, enquiry_note: string|null, company_note: string|null, materials: list<array{list: string, text: string, amount: string|null}>, quote: array{payable: string|null, state: string}|null, visit: array{photo_count: int, invoices: list<array{address: string, number: string, payable: string, paid: bool, paid_on: string|null}>}|null}
     */
    public function __invoke(AppointmentDetail $detail, string $company, string $appointment): JsonResponse
    {
        return response()->json($detail->of(strtolower($appointment)) ?? throw new NotFoundHttpException)
            ->header('Cache-Control', 'private, no-store');
    }
}
