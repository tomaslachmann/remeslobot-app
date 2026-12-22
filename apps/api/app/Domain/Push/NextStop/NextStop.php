<?php

namespace App\Domain\Push\NextStop;

use App\Domain\Appointments\AppointmentDay;
use App\Domain\Appointments\Calendar\AppointmentParts;
use App\Domain\Appointments\Calendar\StoredAppointments;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Company\Company;
use App\Domain\Rooms\Outbound\QuietHours;
use App\Support\Time\NoHolidays;
use App\Support\Time\TimeRange;
use Carbon\CarbonImmutable;

/**
 * Další zastávka člena (#495): první dnešní domluvená část termínu, která ještě neskončila (rozdělaná návštěva je
 * zastávkou až do konce). Nabídka ani nepotvrzený přesun zastávku nemění. V noční zdi ({@see QuietHours::wall()})
 * zastávka není, takže se telefon v noci sám nerozsvítí.
 *
 * Odjezd z adresy zastávku zatím neukončí: server polohu telefonu nezná (příjezd a odjezd nemá ticket), končí koncem termínu.
 *
 * @phpstan-type NextStopDevice array{push_token: string|null, live_activity_token: string|null, live_activity_start_token: string|null, live_activity_started_at: string|null, next_stop_sent: string|null}
 */
final readonly class NextStop
{
    /**
     * @param  string  $startsAt  s posunem pásma firmy
     * @param  string  $endsAt  s posunem pásma firmy
     */
    public function __construct(
        public string $appointmentId,
        public string $startsAt,
        public string $endsAt,
        public string $job,
        public ?string $customer,
        public ?string $place,
    ) {}

    /** Ve firmě z `CompanyContext::run()`. */
    public static function of(string $userId, Company $company, CarbonImmutable $now): ?self
    {
        if (QuietHours::wall($company)->nextOpening($now, new NoHolidays)?->equalTo($now) !== true) {
            return null;
        }
        $timezone = $company->timezone;
        $today = $timezone->localDate($now);
        $days = app(StoredAppointments::class)->occupying($userId, new TimeRange($now, $timezone->days($today, $today)->end));
        $day = array_values(array_filter($days, fn (AppointmentDay $day) => $day->state === AppointmentState::Agreed->value))[0] ?? null;
        if ($day === null) {
            return null;
        }
        $part = app(AppointmentParts::class)->ofDays([$day], $timezone)[0];

        return new self($part['appointment_id'], $part['start'], $part['end'], $part['job'], $part['customer'], $part['place']);
    }

    /** Čas začátku `H:i` v pásmu firmy. */
    public function time(): string
    {
        return CarbonImmutable::parse($this->startsAt)->format('H:i');
    }

    /** Otisk obsahu: jiný otisk = telefon se to má dozvědět. */
    public function key(): string
    {
        return hash('sha256', json_encode($this->data(), JSON_THROW_ON_ERROR));
    }

    /**
     * Fakta pro aplikaci; prázdné pole chybí.
     *
     * @return array<string, string>
     */
    public function data(): array
    {
        return array_filter([
            'appointment_id' => $this->appointmentId,
            'starts_at' => $this->startsAt,
            'ends_at' => $this->endsAt,
            'job' => $this->job,
            'customer' => $this->customer,
            'place' => $this->place,
        ], fn (?string $value) => $value !== null && $value !== '');
    }
}
