<?php

namespace Tests\Support\Proposals;

use App\Domain\Events\CueSubject;
use App\Domain\Proposals\Subjects\ProposalSubject;

/**
 * Subjekt registrovaný jen v testu (jako budoucí rozhovor, #42): existuje každé ID.
 */
final class TestSubject implements ProposalSubject
{
    public function name(): string
    {
        return 'test_subject';
    }

    public function assertExists(string $id): void {}

    public function customerId(string $id): ?string
    {
        return null;
    }

    public function roomIds(array $ids): array
    {
        return [];
    }

    public function ownedBySubjectUser(): bool
    {
        return false;
    }

    public function cueSubject(string $id): ?CueSubject
    {
        return null;
    }

    public function mergedIds(string $id): array
    {
        return [$id];
    }
}
