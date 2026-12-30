<?php

namespace App\Domain\Assistant\Tools\HoldAppointment;

use App\Domain\Actions\Result;
use App\Domain\Appointments\Appointment;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Company\Company;
use App\Support\Tenancy\CompanyContext;

/**
 * Fakta podrženého nebo přesunutého termínu pro kontrolu odpovědi (#1179): z kódu, ne z volání ani ze slov zákazníka.
 * Čekající termín je zákazníkovi podržený a potvrzení dostane zákazník zvlášť (šablona konzumentu
 * `appointments.customer_confirmations`, #673); domluvený tyhle údaje nemá. K tomu `parts`, na kdy termín je, a
 * `replaces_agreed_appointment`: domluvený termín, který nový čas po potvrzení nahradí (přesun), nebo `null` u nové
 * návštěvy. Bez něj kontrola přesun od nové návštěvy nepozná (#137).
 * Když zákazník mezitím napíše a potvrzení se stáhne, řekne mu ho Bára v tahu na jeho zprávu (#793).
 */
final class HeldReachDetails
{
    private const array AWAITING = ['held_for' => 'customer', 'awaiting' => 'tradesman_confirmation', 'on_confirmation' => 'customer_notified'];

    /**
     * Fakta z výsledku `$result` jednoho volání. Čas jen dokud je termín ve stavu, ve kterém ho volání nechalo: co
     * řemeslník mezitím potvrdil nebo co skončilo, už podržené není.
     *
     * @return array<string, mixed>
     */
    public static function of(AssistantTurn $turn, Result $result): array
    {
        $state = $result->data['state'] ?? null;
        $times = CompanyContext::run($turn->companyId, fn (): array => self::times($result->data['appointment_id'] ?? null, $state));

        return [...($state === AppointmentState::AwaitingTradesman->value ? self::AWAITING : []), ...$times];
    }

    /** @return array{parts?: list<array{starts_at: string, ends_at: string}>, replaces_agreed_appointment?: array{id: string, state: string, parts: list<array{starts_at: string, ends_at: string}>}|null} */
    private static function times(mixed $id, mixed $state): array
    {
        $appointment = is_string($id) ? Appointment::query()->find($id) : null;
        if ($appointment === null || $appointment->state->value !== $state) {
            return [];
        }
        $timezone = Company::current()->timezone;
        $replaced = $appointment->replaces_appointment_id;

        return [
            'parts' => $appointment->facts($timezone)['parts'],
            'replaces_agreed_appointment' => $replaced === null ? null : Appointment::query()->findOrFail($replaced)->facts($timezone),
        ];
    }
}
