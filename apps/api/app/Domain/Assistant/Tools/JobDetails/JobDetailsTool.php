<?php

namespace App\Domain\Assistant\Tools\JobDetails;

use App\Domain\Actions\Risk\Free\Free;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Appointments\Appointment;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Modes\TurnModes;
use App\Domain\Assistant\Tools\CustomerJobs;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\JobDetails\Documents\JobDocuments;
use App\Domain\Assistant\Tools\JobPerson;
use App\Domain\Assistant\Tools\SourcedResult;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Company\Company;
use App\Domain\Quotes\SentQuotes;
use App\Domain\Rooms\RoomCustomer;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\TimeRange;

/**
 * Čtecí nástroj subjektu `get_job_details(job_id)` (#345, část 4c): stav jedné
 * zakázky zákazníka tahu, její termíny, odeslané nabídky a vystavené doklady i s obsahem ({@see JobDocuments}, #635). Zakázka má tvar jako
 * v nástroji `list_open_jobs` ({@see CustomerJobs}), termín `id`, `state` a části s časem. ID zakázky
 * model zná z `open_jobs` v kontextu tahu (#1197) nebo z `list_open_jobs`.
 *
 * Zákazník je zákazník místnosti tahu, nikdy argument modelu. Zakázku jiného zákazníka odmítne
 * brána ({@see JobPerson}: zákazník načtené zakázky ≠ rozsah režimu, `OTHER_CUSTOMER`) a nástroj
 * ji navíc čte jen mezi zakázkami zákazníka tahu ({@see CustomerJobs::ofPerson()}), bez zakázky, která
 * čeká na kontrolu řemeslníka (#738). Čte pod RLS firmy tahu, místnost bez člověka dá prázdný výsledek.
 * Časy částí jsou v pásmu firmy (#621), jako v nástrojích kalendáře. Třída rizika je čtení (značka
 * `Free` na nástroji).
 */
final readonly class JobDetailsTool implements Free, TurnTool
{
    public const string NAME = 'get_job_details';

    public const string NOT_FOUND = 'Zakázka mezi zakázkami zákazníka z místnosti není. Pošli ID z open_jobs v kontextu nebo z nástroje list_open_jobs.';

    private const string DESCRIPTION = 'Stav jedné zakázky zákazníka z místnosti, její termíny (id, state, části s časem), '
        .'odeslané nabídky (id, číslo poslední odeslané verze, stav) a vystavené doklady (id, doc_type, tištěné číslo, stav úhrady) i s obsahem: '.JobDocuments::CONTENT.' '
        .'Stav lapsed označuje nabídku po platnosti. Stav none označuje doklad bez vlastní úhrady. '
        .'ID zakázky vezmi z open_jobs v kontextu nebo z nástroje list_open_jobs. Pro tvrzení v reply_customer vezmi quote_id z id nabídky a invoice_id jen z id dokladu s doc_type invoice. '
        .JobDocuments::SAY_BY_CLAIM;

    private const string SCHEMA = '{"type":"object","properties":{'
        .'"job_id":{"type":"string","description":"ID zakázky zákazníka z open_jobs v kontextu nebo z nástroje list_open_jobs."}'
        .'},"required":["job_id"]}';

    public function __construct(private TurnModes $modes) {}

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

    // TODO(#1019): telefon nemá reply_customer ani kontrolu, a přece by viděl obsah dokladů; rozhodnout, jestli tam patří.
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
            $job = is_string($jobId) ? app(CustomerJobs::class)->ofPerson($customerId, $jobId) : null;
            if ($job === null) {
                return ToolOutcome::error(self::NOT_FOUND);
            }
            $company = Company::current();
            $today = $company->today();
            $times = $this->modes->toolTimesOf($run->turn->mode);

            return SourcedResult::of(self::NAME, [
                ...CustomerJobs::facts($job),
                'appointments' => array_map(fn (Appointment $appointment) => $appointment->factsWith(fn (TimeRange $part): array => $times->slot($part, $company->timezone)), Appointment::ofJob($job->id)->get()->all()),
                'quotes' => SentQuotes::factsOfJob($job->id, $today),
                'documents' => JobDocuments::ofJob($job->id, $today, $times),
            ]);
        });
    }
}
