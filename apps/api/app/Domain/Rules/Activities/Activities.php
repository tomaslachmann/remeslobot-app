<?php

namespace App\Domain\Rules\Activities;

/**
 * Které volitelné činnosti má firma zapnuté: jediné místo, kde se dohoda o činnosti čte. Ptá se ten, kdo činnost
 * spouští sám od sebe, dřív než cokoli udělá; nástroj, kterým si o ni řekne řemeslník, se neptá. Jestli Bára úkon činnosti
 * smí udělat sama a jestli o něm dá vědět, dál rozhoduje `Authorization`. Čte ve firmě z `CompanyContext::run()` volajícího.
 */
interface Activities
{
    /** Je činnost `$name` zapnutá? Bez dohody ne. */
    public function enabled(string $name): bool;

    /** Řekl řemeslník, že činnost `$name` Bára dělat nemá? Vypnutá je i bez dohody ({@see self::enabled()}). */
    public function refused(string $name): bool;

    /**
     * Co ví model v tahu řemeslníka i ve složce myšlení, ať vypnutou činnost sama nenabídne: věty o tom, co Bára sama od
     * sebe nedělá; bez vypnuté činnosti nic. TODO(#746): text pro model bez evalu.
     *
     * @return array{never_on_your_own?: list<string>}
     */
    public function forModel(): array;

    /**
     * Vypnuté činnosti; s `$area` jen ty, jejichž akce patří do téhle oblasti.
     *
     * @return list<OptionalActivity>
     */
    public function off(?string $area = null): array;
}
