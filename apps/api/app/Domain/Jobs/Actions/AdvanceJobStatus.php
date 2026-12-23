<?php

namespace App\Domain\Jobs\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Ceiling\ConcernsCustomer;
use App\Domain\Actions\PersonalInput;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\ConfirmUntilGranted\ConfirmUntilGranted;
use App\Domain\Actions\Risk\WithoutArea;
use App\Domain\Jobs\CloseReason;
use App\Domain\Jobs\Internal\JobRecords;
use App\Domain\Jobs\JobCustomer;
use App\Domain\Jobs\JobStatus;
use App\Domain\Jobs\JobStatusPolicy;

/**
 * Automatický přechod stavu zakázky (synchronní projektor, ADR 0014): povolí ho
 * {@see JobStatusPolicy::allows()}. Volá ho událost jiného modulu (#47 nabídka, #55 protokol)
 * pod zámkem řádku; očekávanou verzi nenese, protože rozhoduje podle aktuálního stavu. S `$reopening` smí
 * přechod otevřít ztracenou nebo zrušenou zakázku (nabídka, #2050); co přesně smí a kam vede, říká jen automat
 * ({@see JobStatusPolicy::reopeningTarget()}).
 */
final readonly class AdvanceJobStatus implements Action, ConcernsCustomer, ConfirmUntilGranted, PersonalInput, WithoutArea
{
    public function __construct(
        public string $jobId,
        public JobStatus $status,
        public ?CloseReason $closeReason = null,
        public ?string $closeNote = null,
        public bool $reopening = false,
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
        $policy = app(JobStatusPolicy::class);

        $to = $this->reopening ? $policy->reopeningTarget($job, $this->status) : $this->status;

        if (! $policy->allows($job->status, $to, $this->reopening)) {
            throw $policy->refusal($job->status, $to);
        }

        return JobRecords::transition($context, $job, $to, false, $this->closeReason, $this->closeNote);
    }
}
