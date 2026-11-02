<?php

namespace App\Domain\Proposals\Subjects;

use App\Domain\Proposals\ProposalsServiceProvider;
use App\Support\Registry\Named;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * Kam návrh patří: místnost, později rozhovor (#42). Do subjektu jde po rozhodnutí událost
 * `proposal.settled`, na kterou navazuje další tah parťáka (#29). Každý subjekt je modul
 * v podsložce `Subjects/<Subjekt>` registrovaný pod {@see ProposalsServiceProvider::SUBJECTS}.
 */
interface ProposalSubject extends Named
{
    /**
     * Subjekt s tímto ID ve firmě z kontextu existuje.
     *
     * @throws ModelNotFoundException ID není UUID, nebo patří jiné firmě (404)
     */
    public function assertExists(string $id): void;
}
