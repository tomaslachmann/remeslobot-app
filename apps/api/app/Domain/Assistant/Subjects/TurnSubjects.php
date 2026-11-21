<?php

namespace App\Domain\Assistant\Subjects;

use App\Domain\Assistant\AssistantServiceProvider;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Support\Registry\NamedRegistry;

/**
 * Registr subjektů tahu (pod {@see AssistantServiceProvider::SUBJECTS}).
 *
 * @extends NamedRegistry<TurnSubject>
 */
final class TurnSubjects extends NamedRegistry
{
    /**
     * Subjekt návrhu, do kterého jde otázka řemeslníkovi z tahu: druh podle subjektu tahu
     * ({@see TurnSubject::proposalSubject()}) a ID subjektu tahu, nikdy argument modelu. Subjekt, který
     * mluví do cizího agregátu (porada do rozhovoru řemeslníka), dá ID sám ({@see AddressedProposals}).
     */
    public function proposalSubjectOf(AssistantTurn $turn): SubjectRef
    {
        $subject = $this->get($turn->subjectType);

        return new SubjectRef($subject->proposalSubject(), $subject instanceof AddressedProposals ? $subject->proposalSubjectId($turn) : $turn->subjectId);
    }

    protected function kind(): string
    {
        return 'Subjekt tahu';
    }

    protected function type(): string
    {
        return TurnSubject::class;
    }
}
