<?php

namespace App\Domain\Proposals\Commands;

use App\Domain\Proposals\Subjects\SubjectRef;

/** Fakta pro navazující rozhovor, pokud se schválený příkaz neprovedl. */
interface FailureFactsCommand extends DeferredCommand
{
    /**
     * Čte hromadně ve firmě volajícího. Text schválené zprávy je zkrácený stejně jako ve výtahu
     * historie (300 znaků, #805), komu je jméno, jinak identifikátor (`Person::shownName()`).
     *
     * @param  array<string, array{subject: SubjectRef, input: array<string, mixed>}>  $calls  podle ID návrhu
     * @return array<string, array{customer?: string, approved_message?: string, approved_message_truncated?: true}> podle ID návrhu
     */
    public function failureFacts(array $calls): array;
}
