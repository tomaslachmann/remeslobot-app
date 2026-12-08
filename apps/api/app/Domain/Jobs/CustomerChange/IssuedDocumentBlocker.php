<?php

namespace App\Domain\Jobs\CustomerChange;

use App\Domain\Documents\Document;

/** Vystavený doklad nese odběratele v okamžiku vystavení a je neměnný (ADR 0003); koncept ne. */
final class IssuedDocumentBlocker implements CustomerChangeBlocker
{
    public function code(): string
    {
        return 'document_issued';
    }

    public function blocks(string $jobId): bool
    {
        return Document::query()->where('job_id', $jobId)->where('state', '<>', Document::DRAFT)->exists();
    }
}
