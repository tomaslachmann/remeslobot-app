<?php

namespace App\Domain\Assistant\Context\Dossier\Subjects\Company;

use App\Domain\Assistant\Context\Dossier\Dossier;
use App\Domain\Assistant\Context\Dossier\Subjects\DossierSubject;
use App\Domain\Company\Company;
use App\Domain\Company\Membership;
use App\Domain\Events\CueSubject;
use App\Domain\Jobs\JobLookup;
use App\Domain\Proposals\Subjects\Conversation\ConversationSubject;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Rules\RuleTarget;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * Celá firma (porada, #263): kdo to je a kolik má otevřených zakázek, firemní dohody a čekající návrhy
 * řemeslníkovi (jeho rozhovor je subjektem návrhů porady). Otevřené věci napříč lidmi, dnešní a zítřejší
 * termíny a včerejší rozhodnutí přinášejí moduly otevřených věcí podle `company_wide` ({@see Dossier}).
 * Kolik zakázek se do složky nevešlo, říká `open_jobs`; zbytek si Bára přečte nástroji pro záznamy.
 */
final readonly class CompanyDossier implements DossierSubject
{
    public function __construct(private JobLookup $jobs) {}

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
        $owner = Membership::eldestOwner($company->id);

        return [
            'who' => ['company_name' => $company->name, 'open_jobs' => $this->jobs->countOpen()],
            'subject_ids' => [$company->id],
            'person_id' => null,
            'job_id' => null,
            'room_id' => null,
            'proposal_subject' => $owner === null ? null : new SubjectRef(ConversationSubject::NAME, $owner),
            'memory' => [],
            'rule_target' => new RuleTarget,
            'company_wide' => true,
        ];
    }
}
