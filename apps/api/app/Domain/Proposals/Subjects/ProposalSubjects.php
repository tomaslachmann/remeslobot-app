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
    protected function kind(): string
    {
        return 'Subjekt návrhu';
    }

    protected function type(): string
    {
        return ProposalSubject::class;
    }
}
