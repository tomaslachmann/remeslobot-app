<?php

namespace App\Domain\Push\NextStop;

use App\Domain\Appointments\Calendar\WorkerSchedule;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Company\Company;
use App\Domain\Push\PushDigest;
use App\Domain\Rooms\Outbound\QuietHours;
use App\Support\Time\NoHolidays;
use App\Support\Time\TimeRange;
use Carbon\CarbonImmutable;

/**
 * Další zastávka člena (#495): první dnešní domluvená část termínu, která ještě neskončila (rozdělaná návštěva je
 * zastávkou až do konce). Nabídka ani nepotvrzený přesun zastávku nemění. Části termínů čte z téhož kalendáře jako
 * aplikace a Bára ({@see WorkerSchedule::between()}).
 *
 * V noci se nová zastávka neukáže (rozhodnutí zakladatele 22. 12. 2026: 22–6, první zastávka dne přijde v 6:00). Zůstává
 * rozdělaná návštěva a to, co na telefonu už je ({@see self::waitsForMorning()}). Hranice noci má jediné místo
 * {@see QuietHours::wall()}.
 *
 * Odjezd z adresy zastávku zatím neukončí: server polohu telefonu nezná, končí koncem termínu (kritérium #495 je otevřené).
 *
 * @phpstan-type NextStopDevice array{push_token: string|null, live_activity_token: string|null, live_activity_start_token: string|null, live_activity_started_at: string|null, live_activity_closed_at: string|null, next_stop_sent: string|null}
 */
final readonly class NextStop
{
    /** Sloupce zařízení, podle kterých se srovnává ({@see self::device()}). */
    public const array DEVICE_COLUMNS = ['push_token', 'live_activity_token', 'live_activity_start_token', 'live_activity_started_at', 'live_activity_closed_at', 'next_stop_sent'];

    /** Stropy délky (znaky): zpráva pro telefon je nejvýš 4 KB a adresa zakázky je v databázi bez limitu. */
    private const int NAME_MAX = 80;

    private const int PLACE_MAX = 140;

    /**
     * @param  string  $startsAt  s posunem pásma firmy
     * @param  string  $endsAt  s posunem pásma firmy
     * @param  bool  $startsThisNight  je noc a zastávka začíná až v ní nebo po ní
     */
    public function __construct(
        public string $appointmentId,
        public string $startsAt,
        public string $endsAt,
        public string $job,
        public ?string $customer,
        public ?string $place,
        private bool $startsThisNight = false,
    ) {}

    /** Ve firmě z `CompanyContext::run()`. */
    public static function of(string $userId, Company $company, CarbonImmutable $now): ?self
    {
        $timezone = $company->timezone;
        $today = $timezone->localDate($now);
        $parts = app(WorkerSchedule::class)->between($userId, new TimeRange($now, $timezone->days($today, $today)->end), $timezone);
        $part = array_values(array_filter($parts, fn (array $part) => $part['state'] === AppointmentState::Agreed->value))[0] ?? null;
        if ($part === null) {
            return null;
        }
        $clip = fn (?string $text, int $max): ?string => $text === null ? null : PushDigest::clip($text, $max);

        return new self(
            $part['appointment_id'], $part['start'], $part['end'],
            PushDigest::clip($part['job'], self::NAME_MAX), $clip($part['customer'], self::NAME_MAX), $clip($part['place'], self::PLACE_MAX),
            self::startsThisNight($company, $now, CarbonImmutable::parse($part['start'])),
        );
    }

    private static function startsThisNight(Company $company, CarbonImmutable $now, CarbonImmutable $start): bool
    {
        $day = QuietHours::wall($company);
        $morning = $day->nextOpening($now, new NoHolidays) ?? $now;

        return $morning > $now && $day->nextOpening($start, new NoHolidays) >= $morning;
    }

    /**
     * Má zastávka na tomhle zařízení počkat do rána? V noci zůstane jen ta, kterou už ukazuje.
     *
     * @param  NextStopDevice  $device
     */
    public function waitsForMorning(array $device): bool
    {
        return $this->startsThisNight && $device['next_stop_sent'] !== $this->key();
    }

    /** @return NextStopDevice zařízení z řádku se sloupci {@see self::DEVICE_COLUMNS} */
    public static function device(\stdClass $row): array
    {
        $text = fn (mixed $value): ?string => is_string($value) ? $value : null;

        return [
            'push_token' => $text($row->push_token),
            'live_activity_token' => $text($row->live_activity_token),
            'live_activity_start_token' => $text($row->live_activity_start_token),
            'live_activity_started_at' => $text($row->live_activity_started_at),
            'live_activity_closed_at' => $text($row->live_activity_closed_at),
            'next_stop_sent' => $text($row->next_stop_sent),
        ];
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
