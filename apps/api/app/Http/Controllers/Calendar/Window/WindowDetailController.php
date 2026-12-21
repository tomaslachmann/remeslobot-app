<?php

namespace App\Http\Controllers\Calendar\Window;

use App\Domain\Appointments\Booking\AlternativeSlots;
use App\Domain\Appointments\Calendar\WorkerSchedule;
use App\Domain\Appointments\Side;
use App\Domain\Assistant\Subjects\TurnClock;
use App\Domain\Calendar\AppointmentKind;
use App\Domain\Calendar\Availability;
use App\Domain\Calendar\CalendarNotConfigured;
use App\Domain\Calendar\CompanyCalendar;
use App\Domain\Company\Company;
use App\Http\Controllers\Calendar\CalendarDetail;
use App\Support\Tenancy\UserContext;
use App\Support\Time\HolidaysNotCovered;
use App\Support\Time\IsoTimeRange;
use App\Support\Time\TimeRange;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final readonly class WindowDetailController implements CalendarDetail
{
    public function __construct(
        private CompanyCalendar $calendar,
        private Availability $availability,
        private AlternativeSlots $offers,
        private WorkerSchedule $schedule,
    ) {}

    /**
     * Okno z bloku v kalendáři přihlášeného člena. Ověří zbývající čas okna a zda ho kalendář dovolí
     * nabídnout na zaměření (bez dojezdu ke konkrétnímu zákazníkovi). Neříká, že už ho někdo nabídl.
     * Neznámá dostupnost je null. Čekající termíny mohou do starého okna mezitím přibýt.
     *
     * @response array{starts_at: string, ends_at: string, available: bool|null, survey_offerable: bool|null, proposals: list<array{appointment_id: string, job: string, start: string, end: string}>}
     */
    public function __invoke(Request $request, string $company): JsonResponse
    {
        $fields = $request->validate([
            'starts_at' => ['required', 'string', 'date_format:Y-m-d\TH:i:sP'],
            'ends_at' => ['required', 'string', 'date_format:Y-m-d\TH:i:sP'],
        ]);
        $window = IsoTimeRange::fromFields($fields);
        $zone = TurnClock::timezone();
        if ($window === null || ! Company::current()->dayOf($window->start)->contains($window)) {
            throw new NotFoundHttpException;
        }

        $worker = UserContext::active();
        $waiting = array_column(Side::awaitingStates(), 'value');
        $proposals = [];
        foreach ($this->schedule->between($worker, $window, $zone) as $part) {
            if (in_array($part['state'], $waiting, true)) {
                $proposals[] = array_intersect_key($part, array_flip(['appointment_id', 'job', 'start', 'end']));
            }
        }

        try {
            [$available, $offerable] = $this->check($worker, $window);
        } catch (HolidaysNotCovered) {
            [$available, $offerable] = [null, null];
        }

        return response()->json([
            ...IsoTimeRange::toFieldsIn($window, $zone),
            'available' => $available,
            'survey_offerable' => $offerable,
            'proposals' => $proposals,
        ])->header('Cache-Control', 'private, no-store');
    }

    /** @return array{bool|null, bool|null} */
    private function check(string $worker, TimeRange $window): array
    {
        $now = TurnClock::now();
        if ($window->end <= $now) {
            return [false, false];
        }
        $remaining = new TimeRange(max($now, $window->start), $window->end);
        $known = $this->calendar->known($worker, $remaining);
        if ($known instanceof CalendarNotConfigured || $known->unknown !== []) {
            return [null, null];
        }
        foreach ($this->availability->slots($known->snapshot, $remaining) as $free) {
            if (! $free->contains($remaining)) {
                continue;
            }
            $offers = $this->offers->windows($worker, AppointmentKind::Survey, $remaining, $now);
            if ($offers === null || $offers->minutes === null) {
                return [true, null];
            }
            foreach ($offers->windows as $offer) {
                $inside = $offer->intersection($remaining);
                if ($inside !== null && $inside->start->addMinutes($offers->minutes) <= $inside->end) {
                    return [true, true];
                }
            }

            return [true, false];
        }

        return [false, false];
    }
}
