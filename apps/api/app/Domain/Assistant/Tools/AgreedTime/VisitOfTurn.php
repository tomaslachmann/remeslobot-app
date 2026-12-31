<?php

namespace App\Domain\Assistant\Tools\AgreedTime;

use App\Domain\Ai\ToolCall;
use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\EndReason;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Modes\TurnModes;
use App\Domain\Assistant\Tools\CustomerAppointments;
use App\Domain\Assistant\Tools\CustomerJobs;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Company\Company;
use App\Domain\Rooms\RoomCustomer;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\IsoTimeRange;
use Carbon\CarbonImmutable;

/**
 * Návštěva zákazníka místnosti tahu, kterou zákazník v rozhovoru ruší nebo jí mění čas (#1605, #137): jediné místo,
 * kde ho nástroje `cancel_agreed_time` a `change_appointment_time` najdou podle `starts_at` a `job_id` z volání. Který termín
 * zákazník myslí, posoudí model (ADR 0041); kód hledá jen mezi termíny zákazníka místnosti ({@see CustomerAppointments}),
 * `job_id` jen u jeho otevřené zakázky ({@see CustomerJobs::openId()}). Cizí zakázku v `job_id` odmítne už brána
 * (`OTHER_CUSTOMER`, nástroj hlásí zákazníka zakázky přes `JobPerson`); cizí termín ve stejném čase tu není vidět a výsledek
 * o něm nic neprozradí. Víc termínů se nehádá. Nenalezený termín vrátí instruktivní text: domluvené začátky zákazníka,
 * stav termínu zákazníka v tom čase, který domluvený není, nebo že ho zákazník už zrušil (druhé „ruším to“ v dalším tahu
 * dostane pravdu, ne „žádný termín“; review #1779, L2), nebo že se přesunul a na kdy (review #1779, L3). Texty jsou pro model.
 *
 * Domluvený termín a jeho čekající přesun jsou jedna návštěva: hledá-li nástroj i čekající termíny, dostane přesun, protože
 * jen u něj jde čas změnit, ať zákazník mluví o původním, nebo o novém čase.
 *
 * TODO(#746): texty pro model bez evalu.
 */
final readonly class VisitOfTurn
{
    public const string STARTS_AT = 'Začátek domluveného termínu, o kterém zákazník mluví, ISO 8601 s posunem, např. 2026-11-12T09:00:00+01:00 (z get_job_details nebo z rozhovoru).';

    public const string JOB_ID = 'ID otevřené zakázky zákazníka, u které termín je (z open_jobs v kontextu). Nutné, jen když má zákazník v tom čase víc termínů; jinak null.';

    public const string INVALID_TIME = 'starts_at potřebuje čas v ISO 8601 s posunem. Nic se nezměnilo; oprav ho a zavolej nástroj znovu.';

    public const string NOT_OPEN_JOB = CustomerJobs::NOT_OPEN.' Nic se nezměnilo; pošli job_id z open_jobs v kontextu, nebo null.';

    public const string NOT_AGREED = 'S tímhle začátkem nemá zákazník žádný termín, který tenhle nástroj mění. Nic se nezměnilo.';

    public const string AGREED_TIMES = 'Takové termíny zákazníka začínají: %s. Když zákazník myslel některý z nich, zavolej nástroj znovu s jeho začátkem.';

    public const string OTHER_STATE = 'Termín zákazníka v tom čase (appointment_id %s) je ve stavu %s; tímhle nástrojem ho nezměníš a nic se nezměnilo. '
        .'Když máš nástroj withdraw_held_time, odvolá žádost zákazníka, která čeká na řemeslníka; když máš confirm_offered_time, přijme čas, který zákazníkovi nabídl řemeslník. Jinak to předej řemeslníkovi přes ask_tradesman.';

    public const string CANCELLED = 'Termín zákazníka v tom čase (appointment_id %s) už je zrušený; znovu ho nezrušíš ani nepřesuneš a nic se nezměnilo. '
        .'Řekni zákazníkovi po pravdě, že je zrušený; když chce nový termín, najdi mu volný čas přes list_free_slots.';

    public const string MOVED = 'Termín zákazníka v tom čase (appointment_id %s) už neplatí, protože se přesunul: platí termín appointment_id %s se začátkem %s. Nic se nezměnilo. '
        .'Řekni zákazníkovi po pravdě, co platí; když chce zrušit nebo přesunout ten nový, zavolej nástroj znovu s jeho začátkem.';

    public const string AMBIGUOUS = 'V tomhle čase má zákazník víc termínů. Nic se nezměnilo a sama nevybereš, který to je: '
        .'pošli job_id zakázky, o které mluví; když to z rozhovoru poznat nejde, řekni zákazníkovi, že to předáš, a předej to řemeslníkovi přes ask_tradesman.';

    public function __construct(private CustomerAppointments $appointments, private CustomerJobs $jobs, private TurnModes $modes) {}

    /** Termín návštěvy z volání v jednom ze stavů `$states`, které nástroj mění, nebo text pro model, proč žádný není. */
    public function of(ToolCall $call, AssistantTurn $turn, AppointmentState ...$states): Appointment|string
    {
        $start = IsoTimeRange::instant($call->input['starts_at'] ?? null);
        if ($start === null) {
            return self::INVALID_TIME;
        }
        $jobId = $call->input['job_id'] ?? null;
        $job = null;
        if (is_string($jobId)) {
            $person = CompanyContext::run($turn->companyId, fn () => RoomCustomer::of($turn->subjectId));
            $job = $person === null ? null : CompanyContext::run($turn->companyId, fn () => $this->jobs->openId($person, $jobId));
            if ($job === null) {
                return self::NOT_OPEN_JOB;
            }
        }
        $found = array_merge(...array_map(fn (AppointmentState $state): array => $this->appointments->allStartingAt($turn, $start, $state, $job), array_values($states)));

        $visits = array_values(CompanyContext::run($turn->companyId, fn (): array => self::visits($found, $states)));

        return match (count($visits)) {
            0 => $this->missing($turn, $start, $job, array_values($states)),
            1 => $visits[0],
            default => self::AMBIGUOUS,
        };
    }

    /**
     * Termíny `$found` po návštěvách: místo domluveného termínu jeho čekající přesun, je-li v jednom ze stavů `$states`.
     * Přesun jen některého dne začíná ve stejný okamžik jako původní termín, ale druhá návštěva to není.
     *
     * @param  list<Appointment>  $found
     * @param  array<AppointmentState>  $states
     * @return array<string, Appointment>
     */
    private static function visits(array $found, array $states): array
    {
        $visits = [];
        foreach ($found as $appointment) {
            $visit = Appointment::pendingRescheduleOf($appointment->id)->whereIn('state', array_column($states, 'value'))->first() ?? $appointment;
            $visits[$visit->id] = $visit;
        }

        return $visits;
    }

    /**
     * Po pravdě, co zákazník v tom čase má: termín v jiném stavu, zrušený termín, nebo začátky svých termínů ve stavech `$states`.
     *
     * @param  list<AppointmentState>  $states
     */
    private function missing(AssistantTurn $turn, CarbonImmutable $start, ?string $job, array $states): string
    {
        foreach ([AppointmentState::AwaitingTradesman, AppointmentState::AwaitingCustomer] as $state) {
            $found = $this->appointments->allStartingAt($turn, $start, $state, $job);
            if ($found !== []) {
                return sprintf(self::OTHER_STATE, $found[0]->id, $state->value);
            }
        }
        $timezone = CompanyContext::run($turn->companyId, fn () => Company::current()->timezone);
        $times = $this->modes->toolTimesOf($turn->mode);
        $cancelled = $this->appointments->allStartingAt($turn, $start, AppointmentState::Cancelled, $job);
        if ($cancelled !== []) {
            $current = CompanyContext::run($turn->companyId, fn () => self::successor($cancelled[0]));

            return $current === null
                ? sprintf(self::CANCELLED, $cancelled[0]->id)
                : sprintf(self::MOVED, $cancelled[0]->id, $current->id, CompanyContext::run($turn->companyId, fn () => $times->momentInText($current->startsAt(), $timezone)));
        }
        $own = array_merge(...array_map(fn (AppointmentState $state): array => $this->appointments->startsInState($turn, $state), $states));
        asort($own);
        $starts = array_map(fn (CarbonImmutable $starts) => $times->momentInText($starts, $timezone), array_values($own));

        return $starts === [] ? self::NOT_AGREED : self::NOT_AGREED.' '.sprintf(self::AGREED_TIMES, implode(', ', $starts));
    }

    /**
     * Termín, který dnes platí místo termínu `$ended` nahrazeného přesunem (`superseded`, review #1779 L3), i přes víc
     * přesunů po sobě; `null`, když `$ended` přesun nenahradil, nebo když nástupce už taky neplatí (pak je zrušený).
     */
    private static function successor(Appointment $ended): ?Appointment
    {
        $current = $ended;
        while ($current?->end_reason === EndReason::Superseded) {
            $current = Appointment::query()->where('replaces_appointment_id', $current->id)
                ->whereIn('state', [AppointmentState::Agreed->value, AppointmentState::Cancelled->value])->first();
        }

        return $current !== null && $current->id !== $ended->id && $current->state === AppointmentState::Agreed ? $current : null;
    }
}
