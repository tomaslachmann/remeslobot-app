<?php

namespace App\Domain\Rules\Kinds;

use App\Domain\Actions\Rejection;
use App\Domain\Rules\Internal\RuleRecords;
use App\Domain\Rules\RuleInEffect;

/**
 * Jak nová dohoda souvisí se starší dohodou téhož druhu na stejném rozsahu (#260 b3, review #1431 S1 a kolo 2 S1):
 * kterou Bára musí nahradit, kterou zápis sám ukončí a která platí dál vedle nové (`null`).
 */
enum AgreementRelation
{
    /** Obě platit nemůžou: u druhu, který se nesčítá, ji nová nahradit musí (`supersedes`). */
    case Replaces;

    /**
     * Nová starší odporuje a ta by dál jen visela jako platná, ačkoli nic nerozhoduje: karta ji ukáže a zápis ji ukončí
     * ({@see RuleRecords}); není to volba modelu.
     */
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
     * Které z dohod `$agreements` téhož druhu na stejném rozsahu mají k nové s parametry `$params` tenhle vztah.
     *
     * @param  array<string, mixed>  $params
     * @param  list<RuleInEffect>  $agreements
     * @return list<RuleInEffect>
     */
    public function among(RuleKind $kind, array $params, array $agreements): array
    {
        return array_values(array_filter($agreements, fn (RuleInEffect $old): bool => self::between($kind, $params, $old->params) === $this));
    }

    /**
     * Nahrazení (`supersedes`) dohody, kterou nová nemusí nahradit, odmítne: odporující ukončí zápis sám, ostatní platí vedle.
     *
     * @param  array<string, mixed>  $new
     * @param  array<string, mixed>  $old
     *
     * @throws Rejection `supersede_unrelated`
     */
    public static function requireReplaces(RuleKind $kind, array $new, array $old): void
    {
        if (self::between($kind, $new, $old) !== self::Replaces) {
            throw new Rejection('supersede_unrelated', 'Nahradit jde jen dohodu téže oblasti; odporující dohodu ukončí karta sama, ostatní platí vedle nové.');
        }
    }
}
