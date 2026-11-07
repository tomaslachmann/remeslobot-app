<?php

namespace App\Domain\Assistant\Tools\JobStatus;

use App\Domain\Actions\Risk\Free\Free;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Appointments\Appointment;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Tools\CustomerJobs;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\JobPerson;
use App\Domain\Assistant\Tools\SourcedResult;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Company\Company;
use App\Domain\Jobs\JobLookup;
use App\Domain\Rooms\RoomCustomer;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\IsoTimeRange;
use App\Support\Time\TimeRange;

/**
 * Čtecí nástroj subjektu `job_status(job_id)` (#345, část 4c; zakladatel 4. 11. 2026: „Nástroje
 * open_jobs + job_status“): stav jedné zakázky zákazníka tahu a její termíny. Zakázka má tvar jako
 * v nástroji `open_jobs` ({@see CustomerJobs}), termín `id`, `state` a části s časem. ID zakázky
 * model zná jen z `open_jobs` (zakladatel 4. 11. 2026: „Zakázky jen nástrojem“).
 *
 * Zákazník je zákazník místnosti tahu, nikdy argument modelu. Zakázku jiného zákazníka odmítne
 * brána ({@see JobPerson}: zákazník načtené zakázky ≠ rozsah režimu, `OTHER_CUSTOMER`) a nástroj
 * ji navíc čte jen mezi zakázkami zákazníka tahu ({@see JobLookup::ofPerson()}). Čte pod RLS firmy
 * tahu, místnost bez člověka dá prázdný výsledek. Časy částí jsou v pásmu firmy (#621), jako v
 * nástrojích kalendáře. Třída rizika je čtení (značka `Free` na nástroji).
 */
final readonly class JobStatusTool implements Free, TurnTool
{
    public const string NAME = 'job_status';

    public const string NOT_FOUND = 'Zakázka mezi zakázkami zákazníka z místnosti není. Přečti zakázky nástrojem open_jobs a pošli ID odtud.';

    private const string DESCRIPTION = 'Stav jedné zakázky zákazníka z místnosti a její termíny (id, state, části s časem). '
        .'ID zakázky vezmi z nástroje open_jobs. Termíny zakázky open_jobs nevrací; jestli zakázka termín má, zjistíš jen tady.';

    private const string SCHEMA = '{"type":"object","properties":{'
        .'"job_id":{"type":"string","description":"ID zakázky zákazníka z nástroje open_jobs."}'
        .'},"required":["job_id"]}';

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): Tool
    {
        return new Tool(self::NAME, self::DESCRIPTION, self::SCHEMA);
    }

    public function riskType(): string
    {
        return self::class;
    }

    public function person(ToolCall $call, AssistantTurn $turn): ?string
    {
        return JobPerson::of($call, $turn);
    }

    public function defer(ToolCall $call, ToolRun $run): ?Deferral
    {
        return null;
    }

    public function modes(): array
    {
        return [AssistantMode::Customer, AssistantMode::Phone];
    }

    public function run(ToolCall $call, ToolRun $run): ToolOutcome
    {
        $jobId = $call->input['job_id'] ?? null;

        return CompanyContext::run($run->turn->companyId, function () use ($run, $jobId) {
            $customerId = RoomCustomer::of($run->turn->subjectId);
            if ($customerId === null) {
                return SourcedResult::of(self::NAME, null);
            }
            $job = is_string($jobId) ? app(JobLookup::class)->ofPerson($customerId, $jobId) : null;
            if ($job === null) {
                return ToolOutcome::error(self::NOT_FOUND);
            }
            $timezone = Company::current()->timezone;

            return SourcedResult::of(self::NAME, [
                ...CustomerJobs::facts($job),
                'appointments' => array_map(fn (Appointment $appointment) => [
                    'id' => $appointment->id,
                    'state' => $appointment->state->value,
                    'parts' => array_map(fn (TimeRange $part) => IsoTimeRange::toFieldsIn($part, $timezone), $appointment->parts()),
                ], Appointment::ofJob($job->id)->get()->all()),
            ]);
        });
    }
}
