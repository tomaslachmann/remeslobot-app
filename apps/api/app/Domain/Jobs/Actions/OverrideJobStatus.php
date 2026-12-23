<?php

namespace App\Domain\Jobs\Actions;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\AggregateVersion;
use App\Domain\Actions\Ceiling\ConcernsCustomer;
use App\Domain\Actions\ExpectsVersion;
use App\Domain\Actions\PersonalInput;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\Actions\Risk\FreeForUser\FreeForUser;
use App\Domain\Jobs\CloseReason;
use App\Domain\Jobs\Internal\JobRecords;
use App\Domain\Jobs\JobCustomer;
use App\Domain\Jobs\JobStatus;
use App\Domain\Jobs\JobStatusPolicy;

/**
 * Ruční přepsání stavu zakázky: člověk může nastavit i stav, který by automatický přechod
 * nedovolil (typicky oprava omylu dozadu). Co smí, rozhoduje {@see JobStatusPolicy::allowsOverride()}.
 * Uzavřenou zakázku vrátí jen do stavu před uzavřením ({@see JobStatusPolicy::reopenStatus()}).
 * Přepis se zapíše do `status_overridden` a do události; pozdější automatický přechod
 * ho přebije. Verze se ověří dřív než pravidla: zastaralý příkaz je konflikt (ADR 0038).
 *
 * Třída rizika podle rozhodnutí zakladatele 25. 11. 2026 v #1574 (stav se mění rovnou, s krokem v deníku, který jde
 * vrátit, bez karty): volná za uživatele. Zákazník stav nemění (hranice #1574), proto i `CustomerNever`.
 */
final readonly class OverrideJobStatus implements ConcernsCustomer, CustomerNever, ExpectsVersion, FreeForUser, PersonalInput
{
    public function __construct(
        public string $jobId,
        public JobStatus $status,
        public int $expectedVersion,
        public ?CloseReason $closeReason = null,
        public ?string $closeNote = null,
    ) {}

    public static function personalInput(): array
    {
        return ['closeNote'];
    }

    public function customerId(): string
    {
        return JobCustomer::of($this->jobId);
    }

    /** @throws Rejection */
    public function handle(ActionContext $context): array
    {
        $job = JobCustomer::lockForText($this->jobId, $this->closeNote);
        AggregateVersion::expect($job, $this->expectedVersion);
        $policy = app(JobStatusPolicy::class);

        $reopenTo = $policy->reopenStatus($job);

        if (! $policy->allowsOverride($job->status, $this->status, $reopenTo)) {
            throw $policy->refusal($job->status, $this->status, $reopenTo);
        }

        return JobRecords::transition($context, $job, $this->status, true, $this->closeReason, $this->closeNote);
    }
}
