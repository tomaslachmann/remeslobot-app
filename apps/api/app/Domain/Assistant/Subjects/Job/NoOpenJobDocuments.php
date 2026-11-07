<?php

namespace App\Domain\Assistant\Subjects\Job;

final readonly class NoOpenJobDocuments implements OpenJobDocuments
{
    public function existFor(string $jobId): bool
    {
        // TODO(#48): napojit evidenci dokladů, až bude dostupná.
        return false;
    }
}
