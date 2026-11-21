<?php

namespace App\Domain\Proposals\Types;

use App\Domain\Proposals\Proposal;

/**
 * Druh návrhu, jehož jednotlivé návrhy mají vlastní „druh“ (u schválení odložený příkaz): podle něj jde poznat,
 * že řemeslník opakovaně zahazuje totéž (#228). Druh určuje modul ze strukturovaného obsahu návrhu, text se nečte.
 */
interface KindedType extends ProposalType
{
    /** Druh návrhu `$proposal` (stabilní identifikátor), nebo `null`, když obsah dnešní tvar nepřečte. */
    public function kind(Proposal $proposal): ?string;

    /** Český popis druhu pro řemeslníka (4. pád, „odpověď zákazníkovi“), nebo `null`, když ho druh nemá. */
    public function kindLabel(Proposal $proposal): ?string;
}
