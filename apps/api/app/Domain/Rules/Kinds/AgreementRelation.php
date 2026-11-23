<?php

namespace App\Domain\Rules\Kinds;

use App\Domain\Actions\Rejection;

/**
 * Jak nová dohoda souvisí se starší dohodou téhož druhu na stejném rozsahu (#260 b3, review #1431 S1). Souvisí-li,
 * Bára ji před kartou uvidí a nová ji smí nahradit; nesouvisí-li, platí obě vedle sebe a nahradit ji nesmí.
 */
enum AgreementRelation
{
    /** Obě platit nemůžou: u druhu, který se nesčítá, ji nová nahradit musí. */
    case Replaces;

    /** Obě platit můžou, ale jedna druhé odporuje: Bára ji ukáže a nová ji nahradit smí. */
    case Contradicts;

    /**
     * Vztah podle druhu s parametry z věty ({@see ParamsFromSentence::relation()}); u ostatních druhů souvisí každá.
     *
     * @param  array<string, mixed>  $new
     * @param  array<string, mixed>  $old
     */
    public static function between(RuleKind $kind, array $new, array $old): ?self
    {
        return $kind instanceof ParamsFromSentence ? $kind->relation($new, $old) : self::Replaces;
    }

    /**
     * Nahrazení dohody, která s novou nesouvisí, odmítne.
     *
     * @param  array<string, mixed>  $new
     * @param  array<string, mixed>  $old
     *
     * @throws Rejection `supersede_unrelated`
     */
    public static function requireRelated(RuleKind $kind, array $new, array $old): void
    {
        if (self::between($kind, $new, $old) === null) {
            throw new Rejection('supersede_unrelated', 'Tahle dohoda s novou nesouvisí a platí dál vedle ní, nahradit ji nejde.');
        }
    }
}
