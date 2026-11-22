<?php

namespace App\Domain\Assistant\Context\Dossier\OpenItems\Appointments;

use App\Domain\Assistant\Context\Dossier\Subjects\DossierSubject;
use App\Domain\Jobs\Job;
use App\Domain\Jobs\JobLookup;

/**
 * Zakázky, jejichž termíny se subjektu složky týkají: u zakázky ona sama, u člověka jeho otevřené
 * zakázky, u firmy žádné (ta má vlastní části podle `company_wide`).
 *
 * @phpstan-import-type Focus from DossierSubject
 */
final readonly class SubjectJobs
{
    public function __construct(private JobLookup $jobs) {}

    /**
     * @param  Focus  $focus
     * @return list<string>
     */
    public function ids(array $focus): array
    {
        if ($focus['job_id'] !== null) {
            return [$focus['job_id']];
        }

        return $focus['person_id'] === null ? [] : array_map(fn (Job $job) => $job->id, $this->jobs->forPerson($focus['person_id']));
    }
}
