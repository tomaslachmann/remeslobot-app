<?php

namespace App\Domain\Proposals\Types\Approval\Morning;

use App\Domain\Actions\PayloadFields;
use App\Domain\Actions\Rejection;
use App\Domain\Proposals\Commands\DeferredCommand;
use App\Domain\Proposals\Commands\OffersMorning;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Types\Approval\ApprovalType;
use App\Domain\Proposals\Types\CommandCall;
use Carbon\CarbonImmutable;

/**
 * Volba „Ráno v …“ u schválení ({@see ApprovalType}, #465, rozhodnutí zakladatele 9. 11. 2026: „Ano,
 * nabídnout i u karet“). Schválení se podle příkazu nevětví: volbu nabízí a přijímá jen příkaz, který
 * umí {@see OffersMorning}. Příkaz uloženého návrhu dostane od schválení (`null`, když obsah dnešní tvar
 * nepřečte nebo příkaz už neexistuje).
 */
final class MorningChoice
{
    /**
     * Pole {@see OffersMorning::ANSWER} z odpovědi tak, jak přišlo, ať podpis zařízení sedí na uloženou
     * odpověď; bez pole nic. Jde jen se souhlasem a jen u příkazu s volbou, jinak `invalid_answer`. Volbu
     * přijme i mimo noc jako „Píšu sám“ (okno zpráv otevřené = zpráva nečeká); s vypnutým oknem ji příkaz
     * odmítne hned.
     *
     * @param  array<string, mixed>  $answer
     * @param  array{DeferredCommand, CommandCall}|null  $stored
     * @return array<string, bool>
     *
     * @throws Rejection
     */
    public static function answer(array $answer, bool $approved, Proposal $proposal, ?array $stored): array
    {
        if (! array_key_exists(OffersMorning::ANSWER, $answer)) {
            return [];
        }
        $morning = PayloadFields::flag($answer, OffersMorning::ANSWER, 'invalid_answer');
        $command = $stored[0] ?? null;
        if (! $approved || ! $command instanceof OffersMorning) {
            throw new Rejection('invalid_answer', 'Ráno jde poslat jen schválenou zprávu zákazníkovi.');
        }
        if ($morning) {
            $command->ensureMorningPossible($stored[1]->input, $proposal);
        }

        return [OffersMorning::ANSWER => $morning];
    }

    /**
     * Kdy by zpráva s volbou „Ráno v …“ teď odešla ({@see OffersMorning::morning()}); `null` = volba se
     * nenabízí.
     *
     * @param  array{DeferredCommand, CommandCall}|null  $stored
     */
    public static function at(Proposal $proposal, ?array $stored): ?CarbonImmutable
    {
        return $stored !== null && $stored[0] instanceof OffersMorning ? $stored[0]->morning($stored[1]->input, $proposal) : null;
    }

    /**
     * Do kdy zpráva souhlasu s „Ráno v …“ ještě čeká ({@see OffersMorning::waitingUntil()}); `null` u souhlasu
     * bez volby nebo když už nečeká.
     *
     * @param  array{DeferredCommand, CommandCall}|null  $stored
     */
    public static function waitingUntil(Proposal $proposal, ?array $stored): ?CarbonImmutable
    {
        $morning = ($proposal->answer[OffersMorning::ANSWER] ?? false) === true;

        return $morning && $stored !== null && $stored[0] instanceof OffersMorning ? $stored[0]->waitingUntil($stored[1]->input, $proposal) : null;
    }
}
