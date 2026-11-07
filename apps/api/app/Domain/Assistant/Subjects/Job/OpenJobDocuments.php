<?php

namespace App\Domain\Assistant\Subjects\Job;

interface OpenJobDocuments
{
    /** Čte v aktuální firmě; dostane jen zakázku, která v ní existuje. */
    public function existFor(string $jobId): bool;
}
