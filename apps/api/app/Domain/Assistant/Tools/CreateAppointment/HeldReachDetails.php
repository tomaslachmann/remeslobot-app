<?php

namespace App\Domain\Assistant\Tools\CreateAppointment;

use App\Domain\Actions\Result;
use App\Domain\Appointments\Appointment;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Company\Company;
use App\Support\Tenancy\CompanyContext;

/**
 * Fakta podržení čekajícího na řemeslníka pro kontrolu odpovědi (#1179): z kódu, ne z volání ani ze slov
 * zákazníka. Čas je zákazníkovi podržený, čeká na potvrzení řemeslníka a potvrzení dostane zákazník zvlášť
 * (šablona konzumentu `appointments.customer_confirmations`, #673); k tomu `parts`, na kdy termín drží, a
 * `replaces_agreed_appointment`: domluvený termín, který nový čas po potvrzení nahradí (přesun), nebo `null` u nové
 * návštěvy. Bez něj kontrola přesun od nové návštěvy nepozná (#137).
 * Když zákazník mezitím napíše a potvrzení se stáhne, řekne mu ho Bára v tahu na jeho zprávu (#793).
 */
final class HeldReachDetails
{
    private const array DETAILS = ['held_for' => 'customer', 'awaiting' => 'tradesman_confirmation', 'on_confirmation' => 'customer_notified'];

    /**
     * @param  list<Result>  $results  výsledky příkazů podržení z tahu, od nejstaršího
     * @return array<string, mixed>
     */
    public static function of(AssistantTurn $turn, array $results): array
    {
        $awaiting = CompanyContext::run($turn->companyId, fn () => self::awaiting($results));

        return $awaiting === null ? self::DETAILS : [...self::DETAILS, ...$awaiting];
    }

    /**
     * Termín, který podržení v tahu doopravdy podrželo (nejnovější první) a který dál čeká na řemeslníka:
     * den a hodina podrženého času. Jinak `null`: termín, který řemeslník mezitím potvrdil nebo který skončil,
     * podržený už není.
     *
     * @param  list<Result>  $results
     * @return array{parts: list<array{starts_at: string, ends_at: string}>, replaces_agreed_appointment: array{id: string, state: string, parts: list<array{starts_at: string, ends_at: string}>}|null}|null
     */
    private static function awaiting(array $results): ?array
    {
        foreach (array_reverse($results) as $result) {
            $id = $result->data['appointment_id'] ?? null;
            $appointment = is_string($id) ? Appointment::query()->find($id) : null;
            if ($appointment?->state === AppointmentState::AwaitingTradesman) {
                $timezone = Company::current()->timezone;
                $replaced = $appointment->replaces_appointment_id;

                return [
                    'parts' => $appointment->facts($timezone)['parts'],
                    'replaces_agreed_appointment' => $replaced === null ? null : Appointment::query()->findOrFail($replaced)->facts($timezone),
                ];
            }
        }

        return null;
    }
}
