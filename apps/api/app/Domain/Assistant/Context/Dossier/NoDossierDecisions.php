<?php

namespace App\Domain\Assistant\Context\Dossier;

use Carbon\CarbonImmutable;

/**
 * Prázdný zdroj rozhodnutí, dokud není tabulka `assistant_decisions`.
 *
 * TODO(#1092): číst `assistant_decisions` subjektu (druh, důvod z výčtu, poznámka, `revisit_at`).
 */
final readonly class NoDossierDecisions implements DossierDecisions
{
    public function of(string $subjectType, string $subjectId, CarbonImmutable $since, int $limit): array
    {
        return [];
    }
}
