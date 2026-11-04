<?php

namespace App\Domain\Proposals\Subjects;

use App\Domain\Proposals\ProposalsServiceProvider;
use App\Support\Registry\NamedRegistry;

/**
 * Registr subjektů návrhu (pod {@see ProposalsServiceProvider::SUBJECTS}).
 *
 * @extends NamedRegistry<ProposalSubject>
 */
final class ProposalSubjects extends NamedRegistry
{
    /**
     * Subjekty, jejichž návrhy patří jen uživateli subjektu ({@see ProposalSubject::ownedBySubjectUser()}).
     *
     * @return list<string>
     */
    public function ownedBySubjectUser(): array
    {
        return array_values(array_map(
            fn (ProposalSubject $subject) => $subject->name(),
            array_filter($this->all(), fn (ProposalSubject $subject) => $subject->ownedBySubjectUser()),
        ));
    }

    /** Smí uživatel `$userId` návrh nad subjektem vidět a zodpovědět? */
    public function visibleTo(string $subjectType, string $subjectId, ?string $userId): bool
    {
        return ! in_array($subjectType, $this->ownedBySubjectUser(), true)
            || ($userId !== null && strtolower($subjectId) === strtolower($userId));
    }

    protected function kind(): string
    {
        return 'Subjekt návrhu';
    }

    protected function type(): string
    {
        return ProposalSubject::class;
    }
}
