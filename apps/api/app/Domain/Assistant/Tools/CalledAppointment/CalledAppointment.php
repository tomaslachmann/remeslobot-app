<?php

namespace App\Domain\Assistant\Tools\CalledAppointment;

use App\Domain\Ai\ToolCall;
use App\Domain\Appointments\Actions\CancelForTradesman;
use App\Domain\Appointments\Appointment;
use App\Domain\Assistant\Tools\CancelAppointment\CancellableAppointment;
use App\Domain\Assistant\Tools\RescheduleAppointment\MovableAppointment;
use App\Domain\Calendar\AppointmentState;
use App\Support\Tenancy\CompanyContext;
use Closure;
use Illuminate\Support\Str;

/**
 * Termín z `appointment_id` volání nástroje nad jedním termínem a jediné rozřazení jeho stavu (review #1920 S4):
 * nenalezený, skončený, čekající na řemeslníka (žádost zákazníka), už začatý, nebo otevřený. Nástroj dosadí jen své
 * texty ({@see CancellableAppointment} pro zrušení, {@see MovableAppointment} pro přesun) a případnou další podmínku.
 * Který termín myslí, určí model z čtecích nástrojů (ADR 0041); kód jen hledá ve firmě tahu (RLS) a čte stav.
 */
final readonly class CalledAppointment
{
    /**
     * @param  string  $ended  věta skončeného termínu s `%s` pro důvod konce
     * @param  array<string, string>  $endedBecause  důvod konce podle `end_reason`
     */
    public function __construct(
        private string $notFound,
        private string $awaitsHim,
        private string $started,
        private string $ended,
        private array $endedBecause,
    ) {}

    /**
     * Otevřený termín z volání, nebo text pro model, proč s ním nástroj nic neudělá; čte v kontextu firmy tahu.
     * `$further` dostane otevřený termín a vrátí text dalšího odmítnutí, nebo `null`.
     *
     * @param  (Closure(Appointment): ?string)|null  $further
     */
    public function open(ToolCall $call, string $companyId, ?Closure $further = null): Appointment|string
    {
        return CompanyContext::run($companyId, function () use ($call, $further): Appointment|string {
            $id = self::id($call);
            $appointment = $id === null ? null : Appointment::query()->find($id);

            return match (true) {
                $appointment === null => $this->notFound,
                in_array($appointment->state, [AppointmentState::Cancelled, AppointmentState::Released], true) => $this->ended($appointment->end_reason?->value),
                $appointment->state === AppointmentState::AwaitingTradesman => $this->awaitsHim,
                CancelForTradesman::started($appointment) => $this->started,
                default => ($further === null ? null : $further($appointment)) ?? $appointment,
            };
        });
    }

    /** Věta skončeného termínu podle důvodu konce. */
    public function ended(?string $reason): string
    {
        return sprintf($this->ended, $this->endedBecause[$reason ?? ''] ?? 'Ten termín už neplatí.');
    }

    /** `appointment_id` z volání jako UUID malými písmeny, nebo `null`. */
    public static function id(ToolCall $call): ?string
    {
        $id = $call->input['appointment_id'] ?? null;

        return is_string($id) && Str::isUuid($id) ? strtolower($id) : null;
    }
}
