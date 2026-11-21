<?php

namespace App\Domain\Assistant\Evidence\Cards;

use App\Domain\Assistant\Evidence\EvidenceKind;
use App\Domain\Proposals\Proposal;

/**
 * Karta řemeslníkovi (`proposals/<uuid>`), jak ji nesou postřehy ve složce (#1216): o vzor z odpovědí na karty, nebo
 * o jednu jeho odpověď se nabídka opře. Karta jiné firmy pod RLS není.
 */
final readonly class CardEvidence implements EvidenceKind
{
    public const string NAME = 'proposals';

    public function name(): string
    {
        return self::NAME;
    }

    public function exists(string $id): bool
    {
        return Proposal::query()->whereKey($id)->exists();
    }
}
