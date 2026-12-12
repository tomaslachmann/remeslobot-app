<?php

namespace App\Domain\Assistant\Tools\ChangeJobStatus;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Outcome;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\Tools\ChangeJobStatus\Watcher\ChangeJobStatusOnAnswerTool;
use App\Domain\Assistant\Tools\JobPerson;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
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
 * Společné jádro nástrojů stavu zakázky: z věty řemeslníka v rozhovoru ({@see ChangeJobStatusTool}, #1574) a z jeho
 * odpovědi na otázku myšlení ({@see ChangeJobStatusOnAnswerTool}, #1914). Argumenty `job_id`, `status`, `close_reason`
 * a `note`, ruční přepis {@see OverrideJobStatus} s aktuální verzí za aktéra volání a odmítnutí z
 * {@see JobStatusPolicy::refusal()} jako fakt pro model. Varianty se liší jen tím, co model po změně udělá
 * (`$replies`); zakázka, do které se zapisuje, je vždy `job_id` z argumentu ({@see JobPerson::jobId()}).
 *
 * @phpstan-type Replies array{changed: string, already: string, live: string, notReopenableClosed: string}
 */
final readonly class JobStatusChange
{
    /** Hodnota `status`, která uzavřenou zakázku vrátí do stavu před uzavřením. */
    public const string REOPEN = 'reopen';

    public const string UNKNOWN_JOB = 'Stav se nezměnil: '.JobPerson::NOT_FOUND;

    public const string NOT_REOPENABLE = 'Stav se nezměnil: zakázka není uzavřená, takže není co vracet. Pošli stav, který má mít.';

    public const string CONFLICT = 'Stav se nezměnil: zakázka se mezitím změnila. Přečti ji znovu přes get_record a rozhodni podle toho, co v ní je.';

    /** Pravidla stavů v popisu nástroje, stejná pro obě varianty. */
    public const string RULES = 'Ztraceno (lost) je jen před domluvou, zrušeno (cancelled) až po ní; obojí chce důvod z close_reason. '
        .'Zakázku založenou omylem nemaž: uzavři ji s důvodem created_by_mistake. ';

    public function __construct(private Actions $actions, private JobStatusPolicy $policy) {}

    /**
     * Vlastnosti schématu `job_id`, `status`, `close_reason`, `note`.
     *
     * @return array<string, array<string, mixed>>
     */
    public function properties(): array
    {
        return [
            'job_id' => ['type' => 'string', 'description' => 'ID nebo adresa jobs/… zakázky z search_records nebo get_record.'],
            'status' => ['type' => 'string', 'enum' => [...array_column(JobStatus::cases(), 'value'), self::REOPEN], 'description' => 'Nový stav: enquiry poptávka, quoted nabídnuto, agreed domluveno, in_progress probíhá, completed dokončeno, lost ztraceno, cancelled zrušeno; reopen vrátí uzavřenou zakázku do stavu před uzavřením.'],
            'close_reason' => ['type' => ['string', 'null'], 'enum' => [...array_column(CloseReason::cases(), 'value'), null], 'description' => 'Důvod jen u lost a cancelled: customer_rejected zákazník nechtěl, customer_unresponsive neozval se, price cena, customer_cancelled zrušil zákazník, company_cancelled zrušila firma, created_by_mistake založeno omylem, other jiný. Jinak null.'],
            'note' => ['type' => ['string', 'null'], 'maxLength' => 500, 'description' => 'Krátká poznámka k uzavření, jak ji řekl (např. „konkurence levnější“); jen u lost a cancelled, jinak null.'],
        ];
    }

    /**
     * Změní stav zakázky z `job_id` za aktéra volání; po změně řekne modelu `$replies` varianty.
     *
     * @param  Replies  $replies
     */
    public function run(ToolCall $call, ToolRun $run, array $replies): ToolOutcome
    {
        // Obnovený tah přehraje hotovou změnu dřív, než čte zakázku: ta už má novou verzi i stav a kontrola by ji odmítla.
        $earlier = $this->actions->completed($run->actor(), OverrideJobStatus::class, $run->idempotencyKey);
        if ($earlier !== null) {
            $done = $earlier->data['status'] ?? null;
            $outcome = ToolOutcome::fromAction($earlier, sprintf($replies['already'], is_string($done) ? $done : ''));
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
            return ToolOutcome::error($this->policy->isTerminal($job->status) ? $replies['notReopenableClosed'] : self::NOT_REOPENABLE);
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
        $changed = sprintf($replies['changed'], $job->status->value, $status->value);
        // Termín ani nabídku změna stavu neruší (kód nic sám neruší); u uzavření s živým termínem se Bára zeptá.
        $live = $this->policy->requiresCloseReason($status) && CompanyContext::run($run->turn->companyId, fn (): bool => JobAppointments::hasLive($job->id));

        return ToolOutcome::fromAction($result, $live ? $changed.' '.$replies['live'] : $changed)->touching(new RecordAddress(JobsRecordKind::NAME, $job->id));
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
