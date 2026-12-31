<?php

namespace App\Domain\Rules\Kinds;

/** Druh, jehož dohoda si může s jinou odporovat a Bára se pak zeptá, co má platit (#2538). */
interface AskedInQuestion extends RuleKind
{
    /**
     * Co podle dohody dělá, z ověřených parametrů.
     *
     * @param  array<mixed>  $params
     */
    public function asked(array $params): Spoken;

    /** Čeho se týká odpověď, když si s touhle dohodou jiná odporuje v oblasti `$area` (`null` = ve všech): „u peněz“. */
    public function place(?string $area): string;
}
