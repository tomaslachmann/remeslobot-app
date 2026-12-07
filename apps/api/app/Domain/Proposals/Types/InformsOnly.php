<?php

namespace App\Domain\Proposals\Types;

use App\Domain\Proposals\Proposal;
use Illuminate\Database\Eloquent\Builder;

/**
 * Druh návrhu, jehož (některé) návrhy jen informují, takže nečekají na rozhodnutí řemeslníka (oznámení, ADR 0049 zásada 8,
 * #1822). Takový návrh nemá odpověď „Dobře.“, nepočítá se mezi čekající věci ani do kontextu Báry a nic se k němu nepřipomíná;
 * ve výpisu pro aplikaci je jen zpráva. Která to jsou, říká druh: jednou jako dotaz ({@see self::informing()}, pro výběr
 * čekajících) a jednou nad načteným návrhem ({@see self::informs()}); oba musí platit pro stejné návrhy.
 */
interface InformsOnly extends ProposalType
{
    /**
     * Zúží dotaz na návrhy tohoto druhu, které jen informují.
     *
     * @param  Builder<Proposal>  $query
     */
    public function informing(Builder $query): void;

    /** Jen informuje tenhle návrh tohoto druhu? */
    public function informs(Proposal $proposal): bool;
}
