<?php

namespace App\Domain\Assistant\Tools\ChangeJobStatus;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Outcome;
use App\Domain\Ai\SchemaBudget;
use App\Domain\Ai\Schemas\StrictSchema;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\JobPerson;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\CustomerPortal\Appointments\JobAppointments;
use App\Domain\Drawer\Records\Jobs\JobsRecordKind;
use App\Domain\Drawer\Records\RecordAddress;
use App\Domain\Jobs\Actions\OverrideJobStatus;
use App\Domain\Jobs\CloseReason;
use App\Domain\Jobs\Job;
use App\Domain\Jobs\JobStatus;
use App\Domain\Jobs\JobStatusPolicy;
use App\Support\Tenancy\CompanyContext;

/**
 * Stav zakázky z věty řemeslníka `change_job_status(job_id, status, close_reason, note)` (#1574, story #55 UC-4): „Novák
 * padlo, moc drahý“, „u Nováka hotovo“, „Horáková to zrušila“. Vážný krok, proto vlastní nástroj, ne součást drobných
 * úprav zakázky. Stav, důvod z výčtu {@see CloseReason} i poznámku určí model z věty; kód jen zavolá ruční přepis
 * {@see OverrideJobStatus} s aktuální verzí a odmítnutí z {@see JobStatusPolicy::refusal()} vrátí modelu jako fakt.
 *
 * Zakladatel 25. 11. 2026: stav se mění rovnou, bez karty, s krokem v deníku, který jde vrátit (`ChangeJobStatusStep`);
 * uzavřenou zakázku vrátí `status: reopen` do stavu před uzavřením a v deníku zůstane obojí; omylem založená zakázka se
 * nemaže, uzavře se s důvodem `created_by_mistake`. Zákazníkovi nic neodchází.
 *
 * Schéma není strict: strict nástroje režimu řemeslníka hlídá rozpočet schémat ({@see SchemaBudget}), vstup ověří kód.
 *
 * Jen režim řemeslníka: Hlídač za uživatele nejedná a změna by u něj skončila kartou. Odpověď řemeslníka na otázku
 * myšlení („Jak to dopadlo?“) ale nepřichází v jeho rozhovoru: založí podnět a zpracuje ji další myšlení (Hlídač),
 * které tenhle nástroj nemá, takže stav po ní zůstane (#1914). Zákazník stav nemění (`ToolModeSidesTest`, `CustomerNever`).
 */
final readonly class ChangeJobStatusTool implements TurnTool
{
    public const string NAME = 'change_job_status';

    /** Hodnota `status`, která uzavřenou zakázku vrátí do stavu před uzavřením. */
    public const string REOPEN = 'reopen';

    public const string UNKNOWN_JOB = 'Stav se nezměnil: '.JobPerson::NOT_FOUND;

    public const string NOT_REOPENABLE = 'Stav se nezměnil: zakázka není uzavřená, takže není co vracet. Pošli stav, který má mít.';

    public const string NOT_REOPENABLE_CLOSED = 'Stav se nezměnil: zakázka vznikla rovnou uzavřená a stav před uzavřením nemá, takže ji vrátit nejde. Řekni to řemeslníkovi.';

    public const string LIVE_APPOINTMENT = 'Termín zakázky se tím nezrušil: má čekající nebo domluvený termín. Zeptej se řemeslníka, jestli ho zrušit (cancel_appointment).';

    public const string CHANGED = 'Stav zakázky je změněný z %s na %s. Zákazníkovi nic neodešlo. Řekni řemeslníkovi, co jsi změnila.';

    public const string ALREADY = 'Stav zakázky už je změněný na %s, nic dalšího se nezměnilo. Zákazníkovi nic neodešlo. Řekni řemeslníkovi, co jsi změnila.';

    public const string CONFLICT = 'Stav se nezměnil: zakázka se mezitím změnila. Přečti ji znovu přes get_record a rozhodni podle toho, co v ní je.';

    private const string DESCRIPTION = 'Změní stav zakázky podle toho, co řemeslník řekl: jak to dopadlo, že je hotovo, že to zákazník zrušil, nebo že padlo. '
        .'Mění se rovnou, zákazníkovi nic neodchází. Termíny a nabídky zakázky se tím nemění; když má zakázka termín, výsledek to řekne. Zakázku najdi přes search_records nebo get_record a pošli její job_id; když nepoznáš, kterou myslí, zeptej se. '
        .'Ztraceno (lost) je jen před domluvou, zrušeno (cancelled) až po ní; obojí chce důvod z close_reason. '
        .'Zakázku založenou omylem nemaž: uzavři ji s důvodem created_by_mistake. '
        .'Když řemeslník řekne, že uzavření byl omyl, pošli status reopen a zakázka se vrátí do stavu před uzavřením. '
        .'Když stav nejde změnit, výsledek řekne proč; řekni mu to lidsky a nabídni stav, který jde.';

    public function __construct(private Actions $actions, private JobStatusPolicy $policy) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): Tool
    {
        return new Tool(self::NAME, self::DESCRIPTION, json_encode(StrictSchema::object([
            'job_id' => ['type' => 'string', 'description' => 'ID nebo adresa jobs/… zakázky z search_records nebo get_record.'],
            'status' => ['type' => 'string', 'enum' => [...array_column(JobStatus::cases(), 'value'), self::REOPEN], 'description' => 'Nový stav: enquiry poptávka, quoted nabídnuto, agreed domluveno, in_progress probíhá, completed dokončeno, lost ztraceno, cancelled zrušeno; reopen vrátí uzavřenou zakázku do stavu před uzavřením.'],
            'close_reason' => ['type' => ['string', 'null'], 'enum' => [...array_column(CloseReason::cases(), 'value'), null], 'description' => 'Důvod jen u lost a cancelled: customer_rejected zákazník nechtěl, customer_unresponsive neozval se, price cena, customer_cancelled zrušil zákazník, company_cancelled zrušila firma, created_by_mistake založeno omylem, other jiný. Jinak null.'],
            'note' => ['type' => ['string', 'null'], 'maxLength' => 500, 'description' => 'Krátká poznámka k uzavření, jak ji řekl (např. „konkurence levnější“); jen u lost a cancelled, jinak null.'],
        ]), StrictSchema::JSON_FLAGS));
    }

    /** Třída rizika je typ akce (ADR 0041): volná za uživatele, zákazník nikdy. */
    public function riskType(): string
    {
        return OverrideJobStatus::class;
    }

    /** Zákazník zakázky z `job_id`; místnost tah řemeslníka nemá. */
    public function person(ToolCall $call, AssistantTurn $turn): ?string
    {
        return JobPerson::ofJob($call, $turn);
    }

    public function defer(ToolCall $call, ToolRun $run): ?Deferral
    {
        return null;
    }

    /** TODO(#1914): změna stavu z odpovědi na otázku myšlení (Hlídač) čeká na rozhodnutí zakladatele. */
    public function modes(): array
    {
        return [AssistantMode::Tradesman];
    }

    public function run(ToolCall $call, ToolRun $run): ToolOutcome
    {
        // Obnovený tah přehraje hotovou změnu dřív, než čte zakázku: ta už má novou verzi i stav a kontrola by ji odmítla.
        $earlier = $this->actions->completed($run->actor(), OverrideJobStatus::class, $run->idempotencyKey);
        if ($earlier !== null) {
            $done = $earlier->data['status'] ?? null;
            $outcome = ToolOutcome::fromAction($earlier, sprintf(self::ALREADY, is_string($done) ? $done : ''));
            $jobId = $earlier->data['job_id'] ?? JobPerson::jobId($call);

            return is_string($jobId) ? $outcome->touching(new RecordAddress(JobsRecordKind::NAME, $jobId)) : $outcome;
        }
        $jobId = JobPerson::jobId($call);
        $job = $jobId === null ? null : CompanyContext::run($run->turn->companyId, fn (): ?Job => Job::query()->find($jobId));
        if ($job === null) {
            return ToolOutcome::error(self::UNKNOWN_JOB);
        }
        $status = $this->target($call->input['status'] ?? null, $job, $run);
        if ($status === null) {
            return ToolOutcome::error($this->policy->isTerminal($job->status) ? self::NOT_REOPENABLE_CLOSED : self::NOT_REOPENABLE);
        }
        $reason = is_string($call->input['close_reason'] ?? null) ? CloseReason::tryFrom($call->input['close_reason']) : null;
        $note = is_string($call->input['note'] ?? null) ? $call->input['note'] : null;
        $result = $this->actions->run($run->actor(), new OverrideJobStatus($job->id, $status, $job->version, $reason, $note), $run->idempotencyKey);
        if ($result->outcome === Outcome::Conflict) {
            return ToolOutcome::fromAction($result, self::CONFLICT);
        }
        if (! $result->ok()) {
            return ToolOutcome::fromAction($result, 'Stav se nezměnil: '.$result->reason.' '.json_encode($result->data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        }
        $changed = sprintf(self::CHANGED, $job->status->value, $status->value);
        // Termín ani nabídku změna stavu neruší (kód nic sám neruší); u uzavření s živým termínem se Bára zeptá.
        $live = $this->policy->requiresCloseReason($status) && CompanyContext::run($run->turn->companyId, fn (): bool => JobAppointments::hasLive($job->id));

        return ToolOutcome::fromAction($result, $live ? $changed.' '.self::LIVE_APPOINTMENT : $changed)->touching(new RecordAddress(JobsRecordKind::NAME, $job->id));
    }

    /** Cílový stav: vyjmenovaný stav, nebo u `reopen` stav před uzavřením; `null`, když uzavřená zakázka žádný nemá. */
    private function target(mixed $requested, Job $job, ToolRun $run): ?JobStatus
    {
        if ($requested === self::REOPEN) {
            return CompanyContext::run($run->turn->companyId, fn (): ?JobStatus => $this->policy->reopenStatus($job));
        }

        // Jiný stav mimo výčet odmítne už brána podle schématu.
        return JobStatus::tryFrom(is_string($requested) ? $requested : '');
    }
}
