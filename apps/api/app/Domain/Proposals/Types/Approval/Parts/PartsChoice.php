<?php

namespace App\Domain\Proposals\Types\Approval\Parts;

use App\Domain\Actions\Rejection;
use App\Domain\Proposals\Commands\ChoosesParts;
use App\Domain\Proposals\Commands\DeferredCommand;
use App\Domain\Proposals\Types\Approval\ApprovalType;
use App\Domain\Proposals\Types\CommandCall;

/** Volba částí u schválení ({@see ApprovalType}), kterou nabízí a přijímá jen příkaz s {@see ChoosesParts} (#2538). */
final readonly class PartsChoice
{
    /**
     * Pole, kterým se souhlas s celou kartou rozšíří.
     *
     * @param  array{DeferredCommand, CommandCall}|null  $stored
     * @return array<string, list<int>>
     */
    public static function all(?array $stored): array
    {
        return $stored !== null && $stored[0] instanceof ChoosesParts ? [ChoosesParts::ANSWER => $stored[0]->choosable($stored[1]->input)] : [];
    }

    /**
     * Pole volby z odpovědi tak, jak přišlo, ať podpis zařízení sedí na uloženou odpověď. Souhlas musí jmenovat aspoň
     * jednu část a jen ty, které karta nabízí.
     *
     * @param  array<string, mixed>  $answer
     * @param  array{DeferredCommand, CommandCall}|null  $stored
     * @return array<string, list<int>>
     *
     * @throws Rejection `invalid_answer`
     */
    public static function answer(array $answer, bool $approved, ?array $stored): array
    {
        $offered = $approved ? self::all($stored)[ChoosesParts::ANSWER] ?? null : null;
        $given = $answer[ChoosesParts::ANSWER] ?? null;
        if ($offered === null && ! array_key_exists(ChoosesParts::ANSWER, $answer)) {
            return [];
        }
        $chosen = array_values(array_filter(is_array($given) ? $given : [], is_int(...)));
        if ($offered === null || $chosen === [] || $chosen !== $given || array_unique($chosen) !== $chosen || array_diff($chosen, $offered) !== []) {
            throw new Rejection('invalid_answer', 'Takovou odpověď návrh nenabízí.');
        }

        return [ChoosesParts::ANSWER => $chosen];
    }
}
