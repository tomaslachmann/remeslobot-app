<?php

namespace App\Domain\Jobs\Actions;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\AggregateVersion;
use App\Domain\Actions\Ceiling\ConcernsCustomer;
use App\Domain\Actions\ExpectsVersion;
use App\Domain\Actions\PersonalInput;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\FreeForUser\FreeForUser;
use App\Domain\Jobs\Internal\JobRecords;
use App\Domain\Jobs\Job;
use App\Domain\Jobs\JobCustomer;
use App\Domain\Jobs\JobStatusPolicy;

/**
 * Přejmenuje zakázku. Meze názvu jsou stejné jako při založení ({@see Job::checkedTitle()}). Uzavřená
 * zakázka se nepřejmenuje (`job_closed`). Zastaralá verze je konflikt dřív než pravidla (ADR 0038).
 * Stejný název nic nemění, ani verzi, ani událost. Název v události není (ADR 0040).
 * Zakázka jiného zákazníka pod stropem brány neprojde (`ConcernsCustomer`), zakázka jiné firmy je 404.
 *
 * Odmítnutí: `invalid_title`, `job_closed`, `person_erased`.
 */
final readonly class RenameJob implements ConcernsCustomer, ExpectsVersion, FreeForUser, PersonalInput
{
    public function __construct(
        public string $jobId,
        public string $title,
        public int $expectedVersion,
    ) {}

    public static function personalInput(): array
    {
        return ['title'];
    }

    public function customerId(): string
    {
        return JobCustomer::of($this->jobId);
    }

    /** @throws Rejection */
    public function handle(ActionContext $context): array
    {
        $job = JobCustomer::lockForText($this->jobId, $this->title);
        AggregateVersion::expect($job, $this->expectedVersion);
        $title = Job::checkedTitle($this->title);
        if (app(JobStatusPolicy::class)->isTerminal($job->status)) {
            throw new Rejection('job_closed', 'Uzavřená zakázka se nepřejmenovává.');
        }
        if ($job->title === $title) {
            return ['job_id' => $job->id, 'version' => $job->version];
        }

        return JobRecords::rename($context, $job, $title, $this->expectedVersion);
    }
}
