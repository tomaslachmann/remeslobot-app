<?php

namespace App\Domain\Assistant\Context\Dossier\Subjects\Company;

use App\Domain\Assistant\Context\Dossier\Subjects\DossierSubject;
use App\Domain\Company\Company;
use App\Domain\Events\CueSubject;
use App\Domain\Rules\RuleTarget;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * Celá firma (porada): zatím kostra. Kdo to je a firemní dohody; otevřené věci celé firmy, zprávy
 * a paměť přinese TODO(#263).
 */
final readonly class CompanyDossier implements DossierSubject
{
    public function name(): string
    {
        return CueSubject::COMPANY;
    }

    public function focus(string $subjectId): array
    {
        $company = Company::current();
        // Složka firmy je jen složka firmy z kontextu; cizí firma pro ni neexistuje (404).
        if (strtolower($subjectId) !== $company->id) {
            throw (new ModelNotFoundException)->setModel(Company::class, [$subjectId]);
        }

        return [
            'who' => ['company_name' => $company->name],
            'subject_ids' => [$company->id],
            'person_id' => null,
            'job_id' => null,
            'room_id' => null,
            'proposal_subject' => null,
            'memory' => [],
            'rule_target' => new RuleTarget,
        ];
    }
}
