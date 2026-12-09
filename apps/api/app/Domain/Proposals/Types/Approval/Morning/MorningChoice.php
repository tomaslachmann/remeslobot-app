<?php

namespace App\Domain\Proposals\Types\Approval\Morning;

use App\Domain\Actions\PayloadFields;
use App\Domain\Actions\Rejection;
use App\Domain\Proposals\Commands\DeferredCommand;
use App\Domain\Proposals\Commands\OffersMorning;
use App\Domain\Proposals\Commands\StepwiseCommand;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Proposals\Types\Approval\ApprovalType;
use App\Domain\Proposals\Types\Approval\ApprovalWords;
use App\Domain\Proposals\Types\CommandCall;
use App\Domain\Rooms\Outbound\ApprovedMessages;
use App\Domain\Rooms\Outbound\Morning\MorningSend;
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
        if (! $approved || $stored === null || ! $stored[0] instanceof OffersMorning) {
            throw new Rejection('invalid_answer', 'Ráno jde poslat jen schválenou zprávu zákazníkovi.');
        }
        if ($morning) {
            $stored[0]->ensureMorningPossible($stored[1]->input, $proposal);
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
     * Do kdy zpráva zákazníkovi ze souhlasu ještě čeká na okno zpráv, ať čeká po „Ráno v …“, jako následek karty v noci
     * ({@see MorningSend::holdsFollowUp()}), nebo ji drží tiché hodiny (rozhodl orchestrátor 9. 12. 2026: věta
     * {@see ApprovalWords::WAITING} platí u každé karty, jejíž zpráva čeká). Zprávu najde příkaz s volbou ({@see OffersMorning::waitingUntil()}),
     * u řetězu ({@see StepwiseCommand}) je to zpráva návrhu z kroku „zpráva řemeslníka“ ({@see ApprovedMessages::heldUntil()}).
     * Jiný příkaz zprávu návrhu nemá, takže se na ni výpis karet databáze neptá (review #1865 L3). `null`, když karta není
     * schválená nebo zpráva nečeká.
     *
     * @param  array{DeferredCommand, CommandCall}|null  $stored
     */
    public static function waitingUntil(Proposal $proposal, ?array $stored): ?CarbonImmutable
    {
        if ($proposal->outcome !== SettlementOutcome::Approved || $stored === null) {
            return null;
        }
        if ($stored[0] instanceof OffersMorning) {
            return $stored[0]->waitingUntil($stored[1]->input, $proposal);
        }

        return $stored[0] instanceof StepwiseCommand ? app(ApprovedMessages::class)->heldUntil($proposal->id) : null;
    }
}
