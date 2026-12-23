<?php

namespace App\Domain\CustomerPortal\Page;

use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\Booking\AlternativeSlots;
use App\Domain\Appointments\EndReason;
use App\Domain\Appointments\Lifecycle\Command;
use App\Domain\Appointments\Lifecycle\Lifecycle;
use App\Domain\Appointments\Side;
use App\Domain\Calendar\AppointmentState;
use App\Support\Time\IsoTimeRange;
use App\Support\Time\SpokenTime;
use App\Support\Time\TimeRange;
use App\Support\Time\Timezone;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Str;

/**
 * Termín na stránce portálu (#35): stav, kdy je, dokdy padne odpověď a co s ním zákazník nebo kontaktní
 * osoba smí. Kroky nabízí jen ty, které automat za stranu zákazníka dovolí ({@see Lifecycle::allows()});
 * odmítnutí (rozhodnutí orchestrátora 22. 11. 2026) se na stránce zatím neukazuje. Jiné časy jsou dva volné
 * z kalendáře ({@see AlternativeSlots}): k přesunu (rozhodnutí orchestrátora 22. 11. 2026) a po uvolnění
 * k výběru nové žádosti (akceptační kritérium #35). Počítají se jen u karty, která je nabízí.
 *
 * Texty jsou v `lang/cs/portal.php` pod `$copy`: podle stavu, u skončeného termínu podle důvodu konce,
 * když pro něj text je (zákazník, který žádost stáhl sám, nedostane omluvu, že termín nevyšel). Termín, který zákazník do lhůty nepotvrdil, má texty `_unconfirmed` (#231): čeká-li dál
 * („zeptej se“), stránka prošlou lhůtu nejmenuje; uvolněný řekne, že chybělo potvrzení, ať ho uvolnil kdokoli.
 *
 * Každý formulář má vlastní klíč idempotence: dvojí odeslání téhož formuláře se přehraje, různé
 * formuláře se neperou o jeden klíč.
 *
 * @phpstan-type Time array{starts_at: string, ends_at: string, label: string, key: string}
 */
final readonly class PortalAppointment
{
    private const string COPY = 'portal.appointment.';

    /**
     * @param  list<Time>  $moves  časy, na které jde termín přesunout
     * @param  list<Time>  $picks  časy, ze kterých jde po uvolnění vybrat novou žádost
     */
    public function __construct(
        public string $id,
        public int $version,
        public string $copy,
        public string $when,
        public ?string $deadline,
        public ?string $confirmKey,
        public ?string $cancelKey,
        public array $moves,
        public array $picks,
    ) {}

    public static function of(Appointment $appointment, Timezone $timezone, AlternativeSlots $slots): self
    {
        $state = $appointment->state;
        $movable = Lifecycle::allows(Command::Propose, $state, Side::Customer) && ($state !== AppointmentState::Agreed || $appointment->standsAgreed());
        $released = $state === AppointmentState::Released;
        $times = $movable || $released ? self::times($slots->for($appointment), $timezone) : [];

        return new self(
            $appointment->id,
            $appointment->version,
            self::copy($appointment),
            implode(', ', array_map(fn (TimeRange $part) => SpokenTime::between($part, $timezone), $appointment->parts())),
            $appointment->hold_expires_at === null ? null : SpokenTime::on($appointment->hold_expires_at, $timezone),
            Lifecycle::allows(Command::Confirm, $state, Side::Customer) ? self::key() : null,
            Lifecycle::allows(Command::Cancel, $state, Side::Customer) ? self::key() : null,
            $movable ? $times : [],
            $released ? $times : [],
        );
    }

    /** Klíč textů karty: podle důvodu konce, pak podle prošlé lhůty, když pro ně text je, jinak podle stavu. */
    private static function copy(Appointment $appointment): string
    {
        $state = self::COPY.$appointment->state->value;
        $reasons = [$appointment->end_reason, self::unconfirmed($appointment) ? EndReason::Unconfirmed : null];
        $keys = array_map(fn (EndReason $reason): string => $state.'_'.$reason->value, array_filter($reasons));

        return array_find($keys, fn (string $key): bool => Lang::has($key)) ?? $state;
    }

    /**
     * Chybělo do lhůty potvrzení zákazníka? U živého termínu podle lhůty teď („Ještě počkat“ ji prodlouží), u uvolněného podle
     * `escalated_at`: lhůta sama by po čase uplynula i dřív uvolněnému. Termín, který zákazník po lhůtě odmítl, sem nepatří.
     */
    private static function unconfirmed(Appointment $appointment): bool
    {
        return $appointment->state->occupiesTime()
            ? $appointment->hold_expires_at !== null && $appointment->hold_expires_at <= CarbonImmutable::now()
            : $appointment->end_reason === EndReason::Released && $appointment->escalated_at !== null;
    }

    private static function key(): string
    {
        return (string) Str::uuid7();
    }

    /**
     * @param  list<TimeRange>  $ranges
     * @return list<Time>
     */
    private static function times(array $ranges, Timezone $timezone): array
    {
        return array_map(fn (TimeRange $range) => [...IsoTimeRange::toFieldsIn($range, $timezone), 'label' => SpokenTime::of($range->start, $timezone), 'key' => self::key()], $ranges);
    }
}
