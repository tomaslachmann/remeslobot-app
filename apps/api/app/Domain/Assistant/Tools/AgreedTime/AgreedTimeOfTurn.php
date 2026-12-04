<?php

namespace App\Domain\Assistant\Tools\AgreedTime;

use App\Domain\Ai\ToolCall;
use App\Domain\Appointments\Appointment;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Tools\CustomerAppointments;
use App\Domain\Assistant\Tools\CustomerJobs;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Company\Company;
use App\Domain\Rooms\RoomCustomer;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\IsoTimeRange;
use Carbon\CarbonImmutable;

/**
 * Domluvený termín zákazníka místnosti tahu, který zákazník v rozhovoru ruší nebo chce přesunout (#1605): jediné místo,
 * kde ho nástroje `cancel_agreed_time` a `move_agreed_time` najdou podle `starts_at` a `job_id` z volání. Který termín
 * zákazník myslí, posoudí model (ADR 0041); kód hledá jen mezi termíny zákazníka místnosti ({@see CustomerAppointments}),
 * `job_id` jen u jeho otevřené zakázky ({@see CustomerJobs::openId()}). Cizí zakázku v `job_id` odmítne už brána
 * (`OTHER_CUSTOMER`, nástroj hlásí zákazníka zakázky přes `JobPerson`); cizí termín ve stejném čase tu není vidět a výsledek
 * o něm nic neprozradí. Víc termínů se nehádá. Nenalezený termín vrátí instruktivní text: domluvené začátky zákazníka,
 * stav termínu zákazníka v tom čase, který domluvený není, nebo že ho zákazník už zrušil (druhé „ruším to“ v dalším tahu
 * dostane pravdu, ne „žádný termín“; review #1779, L2). Texty jsou pro model.
 *
 * TODO(#746): texty pro model bez evalu.
 */
final readonly class AgreedTimeOfTurn
{
    public const string STARTS_AT = 'Začátek domluveného termínu, o kterém zákazník mluví, ISO 8601 s posunem, např. 2026-11-12T09:00:00+01:00 (z get_job_details nebo z rozhovoru).';

    public const string JOB_ID = 'ID otevřené zakázky zákazníka, u které termín je (z open_jobs v kontextu). Nutné, jen když má zákazník v tom čase víc domluvených termínů; jinak null.';

    public const string INVALID_TIME = 'starts_at potřebuje čas v ISO 8601 s posunem. Nic se nezměnilo; oprav ho a zavolej nástroj znovu.';

    public const string NOT_OPEN_JOB = CustomerJobs::NOT_OPEN.' Nic se nezměnilo; pošli job_id z open_jobs v kontextu, nebo null.';

    public const string NOT_AGREED = 'S tímhle začátkem nemá zákazník žádný domluvený termín. Nic se nezměnilo.';

    public const string AGREED_TIMES = 'Domluvené termíny zákazníka začínají: %s. Když zákazník myslel některý z nich, zavolej nástroj znovu s jeho začátkem.';

    public const string OTHER_STATE = 'Termín zákazníka v tom čase (appointment_id %s) není domluvený, je ve stavu %s; tímhle nástrojem ho nezměníš a nic se nezměnilo. '
        .'Žádost zákazníka, která čeká na řemeslníka, odvolá withdraw_held_time; čas, který zákazníkovi nabídl řemeslník, buď přijme confirm_offered_time, nebo to předej řemeslníkovi přes ask_tradesman.';

    public const string CANCELLED = 'Termín zákazníka v tom čase (appointment_id %s) už je zrušený; znovu ho nezrušíš ani nepřesuneš a nic se nezměnilo. '
        .'Řekni zákazníkovi po pravdě, že je zrušený; když chce nový termín, najdi mu volný čas přes list_free_slots.';

    public const string AMBIGUOUS = 'V tomhle čase má zákazník víc domluvených termínů. Nic se nezměnilo a sama nevybereš, který to je: '
        .'pošli job_id zakázky, o které mluví; když to z rozhovoru poznat nejde, řekni zákazníkovi, že to předáš, a předej to řemeslníkovi přes ask_tradesman.';

    public function __construct(private CustomerAppointments $appointments, private CustomerJobs $jobs) {}

    /** Domluvený termín zákazníka místnosti z volání, nebo text pro model, proč žádný není. */
    public function of(ToolCall $call, AssistantTurn $turn): Appointment|string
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
        $agreed = $this->appointments->allStartingAt($turn, $start, AppointmentState::Agreed, $job);

        return match (count($agreed)) {
            0 => $this->missing($turn, $start, $job),
            1 => $agreed[0],
            default => self::AMBIGUOUS,
        };
    }

    /** Po pravdě, co zákazník v tom čase má: termín v jiném stavu, zrušený termín, nebo začátky svých domluvených termínů. */
    private function missing(AssistantTurn $turn, CarbonImmutable $start, ?string $job): string
    {
        foreach ([AppointmentState::AwaitingTradesman, AppointmentState::AwaitingCustomer] as $state) {
            $found = $this->appointments->allStartingAt($turn, $start, $state, $job);
            if ($found !== []) {
                return sprintf(self::OTHER_STATE, $found[0]->id, $state->value);
            }
        }
        $cancelled = $this->appointments->allStartingAt($turn, $start, AppointmentState::Cancelled, $job);
        if ($cancelled !== []) {
            return sprintf(self::CANCELLED, $cancelled[0]->id);
        }
        $timezone = CompanyContext::run($turn->companyId, fn () => Company::current()->timezone);
        $starts = array_map(fn (CarbonImmutable $starts) => IsoTimeRange::instantIn($starts, $timezone), array_values($this->appointments->startsInState($turn, AppointmentState::Agreed)));

        return $starts === [] ? self::NOT_AGREED : self::NOT_AGREED.' '.sprintf(self::AGREED_TIMES, implode(', ', $starts));
    }
}
