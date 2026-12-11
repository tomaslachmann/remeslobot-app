<?php

namespace App\Domain\Assistant\Tools\RescheduleAppointment;

use App\Domain\Actions\Rejection;
use App\Domain\Ai\ToolCall;
use App\Domain\Appointments\Actions\CancelForTradesman;
use App\Domain\Appointments\Appointment;
use App\Domain\Assistant\Tools\CancelAppointment\CancellableAppointment;
use App\Domain\Assistant\Tools\RecordAgreedAppointment\AgreedParts;
use App\Domain\Assistant\Tools\RecordAgreedAppointment\RecordAgreedAppointmentTool;
use App\Domain\Assistant\Tools\RecordAgreedReschedule\RecordAgreedRescheduleTool;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Proposals\Commands\HoldForCustomer\HoldForCustomerCommand;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\TimeRange;
use App\Support\Time\Timezone;

/**
 * Termín z `appointment_id`, který řemeslník chce přesunout (#1601), a jeho nový čas: jediné místo, kde ho najdou
 * nástroje {@see RescheduleAppointmentTool} (přesun kartou se zprávou) a {@see RecordAgreedRescheduleTool} (přesun
 * domluvený mimo aplikaci), a kde se po pravdě řekne, proč přesunout nejde. Přesunout jde domluvený termín a nabídku
 * čekající na zákazníka. Který termín a čas myslí, určí model (ADR 0041); kód hledá ve firmě tahu, čte stav a čas
 * převede stejně jako zápis domluveného ({@see AgreedParts}). Texty jsou pro model. TODO(#746): texty bez evalu.
 */
final class MovableAppointment
{
    public const string NOT_MOVED = 'Nic se nepřesunulo. ';

    public const string NOT_FOUND = self::NOT_MOVED.'Takový termín nenajdu. Najdi ho přes get_day_schedule, get_week_schedule nebo get_record a pošli jeho appointment_id.';

    public const string STARTED = self::NOT_MOVED.'Ten termín už začal nebo proběhl, přesunout ho nejde. Řekni mu to.';

    public const string AWAITS_HIM = self::NOT_MOVED.'Tenhle termín čeká na jeho odpověď (žádost zákazníka). Jiný čas zákazníkovi navrhni přes answer_appointment_card.';

    /** Termín už neplatí; `%s` je věta podle důvodu konce (sdílená se zrušením, {@see CancellableAppointment::ENDED_BECAUSE}). */
    public const string ENDED = self::NOT_MOVED.'%s Řekni mu po pravdě, jak to s ním je; tenhle termín přesunout nejde.';

    /** Přesunutý termín: věta zrušení by radila rušit, tady se přesouvá. */
    public const string SUPERSEDED = 'Ten termín se už přesunul na jiný čas a tenhle neplatí; platí přesunutý. Přečti si aktuální termín (get_day_schedule, get_week_schedule nebo get_record) a zeptej se ho, jestli má přesunout ten.';

    /** Přesun termínu už čeká na zákazníka; `%s` je jeho appointment_id. */
    public const string PENDING = self::NOT_MOVED.'Přesun tohoto termínu už čeká, až ho zákazník potvrdí (appointment_id %s), a původní termín zatím platí. Řekni mu to; když chce jiný čas, přesuň ten čekající přesun.';

    /** Termín z volání, který jde přesunout, nebo text pro model, proč ne; čte v kontextu firmy tahu. */
    public static function open(ToolCall $call, string $companyId): Appointment|string
    {
        return CompanyContext::run($companyId, function () use ($call): Appointment|string {
            $id = CancellableAppointment::id($call);
            $appointment = $id === null ? null : Appointment::query()->find($id);
            $pending = $appointment === null ? null : Appointment::pendingRescheduleOf($appointment->id)->value('id');

            return match (true) {
                $appointment === null => self::NOT_FOUND,
                in_array($appointment->state, [AppointmentState::Cancelled, AppointmentState::Released], true) => self::ended($appointment->end_reason?->value),
                $appointment->state === AppointmentState::AwaitingTradesman => self::AWAITS_HIM,
                CancelForTradesman::started($appointment) => self::STARTED,
                is_string($pending) => sprintf(self::PENDING, $pending),
                default => $appointment,
            };
        });
    }

    /**
     * Části nového času termínu, volné pro jeho pracovníka (čas termínu samého a jeho původního se nepočítá), nebo
     * instruktivní chyba: chyba času z {@see AgreedParts}, obsazeno domluveným termínem, nebo čí čekající termín čas drží.
     * Čte v kontextu firmy volajícího.
     *
     * @param  array{time_taken: string, collides: string}  $taken  věty nástroje pro obsazený čas; `collides` s `%s` pro držitele
     * @return non-empty-list<TimeRange>|string
     */
    public static function during(Appointment $appointment, mixed $parts, Timezone $timezone, string $companyId, array $taken): array|string
    {
        $during = app(AgreedParts::class)->of($appointment->kind, $parts, $appointment->worker_user_id, $timezone);
        if (is_string($during)) {
            return $during;
        }
        try {
            HoldForCustomerCommand::ensureFree($appointment->worker_user_id, $during, $appointment->ownTimeIds());
        } catch (Rejection $rejection) {
            return self::taken($rejection->reasonCode, $rejection->data, $companyId, $taken) ?? throw $rejection;
        }

        return $during;
    }

    /**
     * Věta nástroje pro čas, který drží jiný termín (`time_taken`, `collides_with_hold`, `collides_with_pending`), nebo
     * `null` pro jiné odmítnutí.
     *
     * @param  array<string, mixed>  $data
     * @param  array{time_taken: string, collides: string}  $taken
     */
    public static function taken(string $code, array $data, string $companyId, array $taken): ?string
    {
        return match ($code) {
            'time_taken' => $taken['time_taken'],
            'collides_with_hold', 'collides_with_pending' => sprintf($taken['collides'], RecordAgreedAppointmentTool::holder($companyId, $data['collides_with_appointment_id'] ?? null)),
            default => null,
        };
    }

    private static function ended(?string $reason): string
    {
        $because = [...CancellableAppointment::ENDED_BECAUSE, 'superseded' => self::SUPERSEDED];

        return sprintf(self::ENDED, $because[$reason ?? ''] ?? 'Ten termín už neplatí.');
    }
}
