<?php

namespace App\Http\Controllers\Calendar\Appointment;

use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\Calendar\PastVisits;
use App\Domain\Appointments\Proposer;
use App\Domain\Assistant\Subjects\TurnClock;
use App\Domain\Calendar\AppointmentKind;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Jobs\Briefs\BriefSide;
use App\Domain\Jobs\Briefs\EnquiryBrief;
use App\Domain\Jobs\Job;
use App\Domain\People\Identifiers\Phone\PhoneType;
use App\Http\Controllers\Calendar\CalendarDetail;
use App\Support\Time\IsoTimeRange;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final readonly class AppointmentDetailController implements CalendarDetail
{
    public function __construct(private PastVisits $visits) {}

    /**
     * Aktuální termín včetně zrušeného. Poznámka, nabídka a údaje návštěvy patří celé zakázce.
     * Telefon je první z kontaktů zobrazovaných v detailu člověka. Stav určuje, na koho termín čeká.
     *
     * @response array{id: string, kind: AppointmentKind, state: AppointmentState, parts: list<array{starts_at: string, ends_at: string}>, proposed_by: Proposer, hold_expires_at: string|null, job: string, address: string|null, customer: string|null, initial: string|null, phone: string|null, job_note: string|null, quote_amount: string|null, visit: array{photo_count: int, invoices: list<array{number: string, amount: string, paid: bool, last_payment_on: string|null}>}|null}
     */
    public function __invoke(Request $request, string $company): JsonResponse
    {
        $appointment = Appointment::query()->findOrFail((string) $request->route('appointment'));
        $job = Job::query()->with('customer.identifiers')->findOrFail($appointment->job_id);
        $customer = $job->customer;
        $now = TurnClock::now();
        $zone = TurnClock::timezone();
        $visited = $this->visits->all($now)->whereKey($appointment->id)->exists();

        return response()->json([
            ...$appointment->facts($zone),
            'kind' => $appointment->kind,
            'proposed_by' => $appointment->proposed_by,
            'hold_expires_at' => $appointment->hold_expires_at === null ? null : IsoTimeRange::instantIn($appointment->hold_expires_at, $zone),
            'job' => $job->title,
            'address' => $job->job_site_address,
            'customer' => $customer?->display_name,
            'initial' => $customer?->initial,
            'phone' => collect($customer?->shownIdentifiers() ?? [])->firstWhere('type', PhoneType::NAME)['value'] ?? null,
            'job_note' => EnquiryBrief::ofJob($job->id, BriefSide::Company)?->about,
            'quote_amount' => JobContext::quote($job->id),
            'visit' => $visited ? JobContext::visit($job->id, $zone->localDate($now)) : null,
        ])->header('Cache-Control', 'private, no-store');
    }
}
