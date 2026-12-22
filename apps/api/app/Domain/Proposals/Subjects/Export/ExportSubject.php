<?php

namespace App\Domain\Proposals\Subjects\Export;

use App\Domain\Actions\AggregateLookup;
use App\Domain\Events\CueSubject;
use App\Domain\Exports\CompanyExport;
use App\Domain\Proposals\Subjects\ProposalSubject;

/**
 * Oznámení nad exportem dat firmy (#71): data jsou připravená, nebo se je připravit nepodařilo. Export patří firmě
 * a oznámení vidí každý její uživatel (každý je vlastník). Zákazníka nemá a podnět pro myšlení z oznámení nevzniká:
 * řemeslník si o export řekl sám.
 */
final readonly class ExportSubject implements ProposalSubject
{
    public const string NAME = 'company_export';

    public function name(): string
    {
        return self::NAME;
    }

    public function assertExists(string $id): void
    {
        AggregateLookup::find(CompanyExport::class, $id);
    }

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
