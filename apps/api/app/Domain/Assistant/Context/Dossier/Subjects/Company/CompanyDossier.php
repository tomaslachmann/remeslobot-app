<?php

namespace App\Domain\Assistant\Context\Dossier\Subjects\Company;

use App\Domain\Assistant\Context\Dossier\Dossier;
use App\Domain\Assistant\Context\Dossier\Subjects\DossierSubject;
use App\Domain\Assistant\Subjects\Company\CompanyTurnSubject;
use App\Domain\Company\Company;
use App\Domain\Events\CueSubject;
use App\Domain\Jobs\JobLookup;
use App\Domain\Proposals\Subjects\Conversation\ConversationSubject;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Rules\RuleTargets;
use App\Domain\SpendingCap\Cap\SpendingCap;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * Celá firma (porada, #263): kdo to je, kolik má otevřených zakázek a kde je Bára vůči stropům útraty firmy
 * (`spending_cap`: below, soft, hard, #196; porada podle toho jedná jinak), co o ní Bára už ví (`known_so_far`,
 * {@see KnownSoFar}) a firemní dohody. Otevřené věci
 * napříč lidmi, dnešní a zítřejší termíny a rozhodnutí od poslední porady přinášejí moduly otevřených věcí podle
 * `company_wide` ({@see Dossier}). Kolik zakázek se do složky nevešlo, říká `open_jobs`; zbytek si Bára přečte
 * nástroji pro záznamy.
 */
final readonly class CompanyDossier implements DossierSubject
{
    public function __construct(private JobLookup $jobs, private SpendingCap $cap, private CompanyTurnSubject $subject, private KnownSoFar $known, private RuleTargets $targets) {}

    public function name(): string
    {
        return CueSubject::COMPANY;
    }

    public function jobId(string $subjectId): ?string
    {
        return null;
    }

    public function focus(string $subjectId): array
    {
        $company = Company::current();
        // Složka firmy je jen složka firmy z kontextu; cizí firma pro ni neexistuje (404).
        if (strtolower($subjectId) !== $company->id) {
            throw (new ModelNotFoundException)->setModel(Company::class, [$subjectId]);
        }

        $owner = $this->subject->owner($company->id);

        return [
            'who' => [
                'company_name' => $company->name,
                'open_jobs' => $this->jobs->countOpen(),
                'spending_cap' => strtolower($this->cap->state($company->id)->name),
                'known_so_far' => $this->known->of($company),
            ],
            'subject_ids' => [$company->id],
            'person_id' => null,
            'job_id' => $this->jobId($subjectId),
            'room_id' => null,
            // Vyřízené karty a kroky jsou z rozhovoru vlastníka, kterému porada píše; čekající karty porada čte ze všech rozhovorů.
            'proposal_subject' => $owner === null ? null : new SubjectRef(ConversationSubject::NAME, $owner),
            'memory' => [],
            'rule_target' => $this->targets->company(),
            'company_wide' => true,
        ];
    }
}
