<?php

namespace App\Domain\Assistant\Subjects;

/** Čtení stavu subjektů, které mohou být uzavřené. */
interface CueSubjectState
{
    public function closedWithoutOpenDocuments(string $subjectId): bool;
}
