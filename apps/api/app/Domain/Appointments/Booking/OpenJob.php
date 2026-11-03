<?php

namespace App\Domain\Appointments\Booking;

use App\Domain\Actions\Rejection;
use App\Domain\Jobs\Job;
use App\Domain\Jobs\JobStatusPolicy;

/** Nový čas termínu (podržení, návrh jiného času, přesun) jen u otevřené zakázky. */
final readonly class OpenJob
{
    public function __construct(private JobStatusPolicy $policy) {}

    /** @throws Rejection `job_closed` */
    public function require(Job $job): void
    {
        if (! in_array($job->status, $this->policy->openStatuses(), true)) {
            throw new Rejection('job_closed', 'Uzavřená zakázka nový čas termínu nemá.');
        }
    }
}
