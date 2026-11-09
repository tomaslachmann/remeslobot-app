<?php

namespace App\Domain\Proposals\Commands;

use App\Domain\Proposals\Subjects\SubjectRef;

/** Fakta pro navazující rozhovor, pokud se schválený příkaz neprovedl. */
interface FailureFactsCommand extends DeferredCommand
{
    /**
     * Čte hromadně ve firmě volajícího.
     *
     * @param  array<string, array{subject: SubjectRef, input: array<string, mixed>}>  $calls  podle ID návrhu
     * @return array<string, array{customer?: string, approved_message?: string}> podle ID návrhu
     */
    public function failureFacts(array $calls): array;
}
