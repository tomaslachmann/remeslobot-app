<?php

namespace App\Domain\Rules\Kinds;

/**
 * Vynucený druh z věty, jehož dohodu smí Bára nabídnout i sama z toho, čeho si všimla (#264): doloží ji návrhy, které
 * řemeslník v oblasti schválil za sebou. Druh jen řekne, o kterou oblast se dohoda s danými parametry opírá; důkaz
 * ověří navrhovatel a dohodu potvrdí řemeslník na kartě dohody jako každou jinou (i podpisem, když ho druh chce).
 * Druh z věty bez tohoto rozhraní se z pozorování nenabízí.
 */
interface ProvenByApprovals extends ParamsFromSentence
{
    /**
     * Oblast samostatnosti, ve které schválené návrhy dohodu s ověřenými parametry `$params` doloží; `null`, když se
     * taková dohoda schváleními doložit nedá.
     *
     * @param  array<string, mixed>  $params
     */
    public function approvedArea(array $params): ?string;

    /** Co se schváleními doložit dá, česky pro model: fakt do výsledku nástroje, když nabídne něco jiného. */
    public function provable(): string;
}
