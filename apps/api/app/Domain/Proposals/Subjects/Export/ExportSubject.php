<?php

namespace App\Domain\Proposals\Subjects\Export;

use App\Domain\Actions\AggregateLookup;
use App\Domain\Events\CueSubject;
use App\Domain\Exports\CompanyExport;
use App\Domain\Proposals\Subjects\ProposalSubject;

/**
 * Návrhy nad exportem dat firmy (#71): oznámení, že data jsou připravená nebo se je připravit nepodařilo, a nabídka
 * měsíčního balíku účetní (#2538). Export patří firmě a vidí je každý její uživatel (každý je vlastník). Zákazníka nemá
 * a podnět pro myšlení z nich nevzniká: není nad čím přemýšlet.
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
