<?php

namespace App\Domain\Assistant\Subjects;

/**
 * Subjekt, u kterého jde ověřit, že patří firmě volajícího (podnět a rozhodnutí na cizí subjekt
 * se nezapíšou). Čte ve firmě z `CompanyContext`, takže cizí řádek RLS neukáže.
 */
interface ExistingSubject
{
    public function existsInCompany(string $subjectId): bool;
}
