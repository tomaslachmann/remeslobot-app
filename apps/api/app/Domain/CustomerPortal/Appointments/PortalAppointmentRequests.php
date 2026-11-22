<?php

namespace App\Domain\CustomerPortal\Appointments;

use App\Domain\Actions\Actor;
use App\Domain\Actions\Outcome;
use App\Domain\Actions\Result;
use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\Appointments;
use App\Domain\Calendar\AppointmentState;
use App\Domain\CustomerPortal\PortalLinks;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\TimeRange;
use Closure;
use Illuminate\Support\Str;

/**
 * Kroky zákazníka nebo kontaktní osoby s termínem ze stránky portálu (#35): jen existující akce termínů
 * přes {@see Appointments} a jejich třídy rizika, jako aktér z odkazu pod stropem zakázky odkazu
 * ({@see PortalLinks::actor()}). Termín se hledá jen mezi termíny zakázky odkazu, nikdy podle zakázky
 * ze vstupu. Verze je z vykreslené stránky: termín, který se mezitím změnil, skončí konfliktem.
 *
 * Každý krok vrací `null`, když odkaz neplatí nebo termín k zakázce odkazu nepatří; stránka pak
 * neřekne proč, stejně jako u neplatného odkazu.
 */
final readonly class PortalAppointmentRequests
{
    /** Výběr času po uvolnění, když zakázka mezitím dostala živý termín. */
    public const string LIVE_APPOINTMENT = 'live_appointment';

    public function __construct(private PortalLinks $links, private Appointments $appointments) {}

    public function confirm(string $token, string $appointmentId, int $version, string $key): ?Result
    {
        return $this->on($token, $appointmentId, fn (Actor $actor, Appointment $appointment) => $this->appointments->confirm($actor, $appointment->id, $key, $version));
    }

    /** Domluvený termín zruší, čekající žádost stáhne (automat, `Command::Cancel`). */
    public function cancel(string $token, string $appointmentId, int $version, string $key): ?Result
    {
        return $this->on($token, $appointmentId, fn (Actor $actor, Appointment $appointment) => $this->appointments->cancel($actor, $appointment->id, $key, $version));
    }

    /** Přesun na jiný volný čas: nová žádost čeká na řemeslníka, domluvený původní platí dál (#27, rozhodnutí 4). */
    public function move(string $token, string $appointmentId, int $version, TimeRange $during, string $key): ?Result
    {
        return $this->on($token, $appointmentId, fn (Actor $actor, Appointment $appointment) => $this->appointments->propose($actor, $appointment->id, [$during], $key, $version));
    }

    /**
     * Po uvolnění vybraný čas: nová žádost k téže zakázce, u téhož pracovníka a stejného druhu, která
     * čeká na řemeslníka. Jen u uvolněného termínu a jen dokud zakázka nemá živý termín, stejně jako
     * na stránce ({@see JobAppointments}): jinak by šlo z jednoho uvolněného termínu založit žádostí
     * kolik chce (klíč volí klient).
     */
    public function pick(string $token, string $appointmentId, TimeRange $during, string $key): ?Result
    {
        return $this->on($token, $appointmentId, fn (Actor $actor, Appointment $appointment, bool $live) => match (true) {
            $appointment->state !== AppointmentState::Released => null,
            $live => new Result(Outcome::Rejected, null, ['code' => self::LIVE_APPOINTMENT], 'Zakázka už má živý termín.'),
            default => $this->appointments->hold($actor, $appointment->job_id, $appointment->worker_user_id, $appointment->kind, [$during], $key),
        });
    }

    /** @param Closure(Actor, Appointment, bool): ?Result $command třetí argument: má zakázka živý termín? */
    private function on(string $token, string $appointmentId, Closure $command): ?Result
    {
        $link = $this->links->open($token);
        if ($link === null || ! Str::isUuid($appointmentId)) {
            return null;
        }

        // Termín a aktér se čtou pod RLS firmy odkazu; akci pak pustí `Actions::run` samo ve firmě aktéra.
        /** @var array{Actor, Appointment, bool}|null $found */
        $found = CompanyContext::run($link->company_id, function () use ($link, $appointmentId): ?array {
            $appointment = Appointment::ofJob($link->job_id)->whereKey($appointmentId)->first();

            return $appointment === null ? null : [$this->links->actor($link), $appointment, JobAppointments::hasLive($link->job_id)];
        });

        return $found === null ? null : $command(...$found);
    }
}
