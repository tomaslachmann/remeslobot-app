<?php

namespace App\Domain\Assistant\Tools\CancelAppointment;

use App\Domain\Actions\Result;
use App\Domain\Ai\ToolCall;
use App\Domain\Appointments\Actions\CancelForTradesman;
use App\Domain\Appointments\Appointment;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Tools\AnswerCard\AnswerCardTool;
use App\Domain\Assistant\Tools\CancelMistakenAppointment\CancelMistakenAppointmentTool;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Jobs\JobCustomer;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Str;

/**
 * Termín z `appointment_id`, který řemeslník chce zrušit (#1602): jediné místo, kde ho najdou nástroje
 * {@see CancelAppointmentTool} (se zprávou kartou) a {@see CancelMistakenAppointmentTool} (omyl bez zprávy), a kde se
 * po pravdě řekne, proč zrušit nejde. Který termín myslí, určí model z čtecích nástrojů (ADR 0041); kód jen hledá ve
 * firmě tahu (RLS) a čte stav. Texty jsou pro model. TODO(#746): texty pro model bez evalu.
 */
final class CancellableAppointment
{
    public const string NOT_CANCELLED = 'Nic se nezrušilo. ';

    public const string NOT_FOUND = self::NOT_CANCELLED.'Takový termín nenajdu. Najdi ho přes get_day_schedule, get_week_schedule nebo get_record a pošli jeho appointment_id.';

    public const string STARTED = self::NOT_CANCELLED.'Ten termín už začal nebo proběhl, zrušit ho nejde. Řekni mu to.';

    public const string AWAITS_HIM = self::NOT_CANCELLED.'Tenhle termín čeká na jeho odpověď (žádost zákazníka), zrušit ho nejde. Když ho chce odmítnout, zapiš to na kartu žádosti přes '.AnswerCardTool::NAME.'.';

    /** Termín už neplatí; `%s` je věta podle důvodu konce ({@see self::ENDED_BECAUSE}). */
    public const string ENDED = self::NOT_CANCELLED.'%s Řekni mu po pravdě, jak to s ním je; tenhle termín znovu rušit nejde.';

    /** Proč skončený termín neplatí, podle `end_reason`; „zrušený“ jen u zrušení a stažení (review #1792 S2). */
    public const array ENDED_BECAUSE = [
        'cancelled' => 'Ten termín už je zrušený.',
        'withdrawn' => 'Tuhle žádost zákazník už sám stáhl, termín neplatí.',
        'superseded' => 'Ten termín se přesunul na jiný čas a tenhle už neplatí; přesunutý termín platí. Přečti si aktuální termín (get_day_schedule, get_week_schedule nebo get_record) a zeptej se ho, jestli má zrušit ten.',
        'released' => 'Tahle nabídka už je stažená, termín neplatí.',
        'declined' => 'Ten termín byl odmítnutý, neplatí.',
        'expired' => 'Ten termín vypršel bez jeho potvrzení, neplatí.',
        'unconfirmed' => 'Zákazník ten termín nepotvrdil a uvolnil se, neplatí.',
        'lost_collision' => 'Ten termín se uvolnil, protože jeho čas dostal jiný domluvený termín.',
        'original_cancelled' => 'Tenhle přesun skončil, protože původní termín byl zrušený.',
        'assignment_returned' => 'Ten termín se uvolnil, protože se vrátilo přiřazení zprávy, ze které vznikl.',
    ];

    /** Termín z volání, který jde zrušit, nebo text pro model, proč ne; čte v kontextu firmy tahu. */
    public static function open(ToolCall $call, string $companyId): Appointment|string
    {
        return CompanyContext::run($companyId, function () use ($call): Appointment|string {
            $id = self::id($call);
            $appointment = $id === null ? null : Appointment::query()->find($id);

            return match (true) {
                $appointment === null => self::NOT_FOUND,
                in_array($appointment->state, [AppointmentState::Cancelled, AppointmentState::Released], true) => self::ended($appointment->end_reason?->value),
                $appointment->state === AppointmentState::AwaitingTradesman => self::AWAITS_HIM,
                CancelForTradesman::started($appointment) => self::STARTED,
                default => $appointment,
            };
        });
    }

    /** Zákazník zakázky termínu z `appointment_id`, nikdy argument modelu. */
    public static function person(ToolCall $call, AssistantTurn $turn): ?string
    {
        $id = self::id($call);

        return $id === null ? null : CompanyContext::run($turn->companyId, fn (): ?string => ($job = Appointment::query()->find($id)?->job_id) === null ? null : JobCustomer::of($job));
    }

    /** Proč akce nic nezrušila, po pravdě; `null` = odmítnutí, které společné není. */
    public static function refused(Result $result): ?string
    {
        return match ($result->rejectionCode('')) {
            CancelForTradesman::ENDED => self::ended(is_string($result->data['end_reason'] ?? null) ? $result->data['end_reason'] : null),
            CancelForTradesman::STARTED => self::STARTED,
            'transition_not_allowed' => self::AWAITS_HIM,
            default => null,
        };
    }

    /** `appointment_id` z volání jako UUID malými písmeny, nebo `null`. */
    public static function id(ToolCall $call): ?string
    {
        $id = $call->input['appointment_id'] ?? null;

        return is_string($id) && Str::isUuid($id) ? strtolower($id) : null;
    }

    private static function ended(?string $reason): string
    {
        return sprintf(self::ENDED, self::ENDED_BECAUSE[$reason ?? ''] ?? 'Ten termín už neplatí.');
    }
}
