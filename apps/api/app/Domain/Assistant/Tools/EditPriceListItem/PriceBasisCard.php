<?php

namespace App\Domain\Assistant\Tools\EditPriceListItem;

use App\Domain\Actions\Rejection;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\Subjects\TurnSubjects;
use App\Domain\Assistant\Tools\CommandCards\CommandCards;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Company\Actions\SetPriceBasis;
use App\Domain\Company\Company;
use App\Domain\Documents\PriceBases\PriceBases;
use App\Domain\Proposals\Commands\SetPriceBasis\SetPriceBasisCommand;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Types\CommandCall;

/**
 * Základ cen v ceníku z `edit_price_list_item(price_basis)` (#526, story #524 UC-9): karta „Brát ceny v ceníku jako ceny
 * s DPH?“ s Face ID ({@see SetPriceBasisCommand}), která čekající kartu základu nahradí. Bára dostane, ať řemeslníkovi
 * řekne, že čísla zůstanou a mění se jen jejich význam (zakladatel 25. 11. 2026). Když řemeslník řekne základ, který už
 * platí, čekající karta základu se stáhne, ať nejde omylem podepsat (stejně jako úprava položky, review #2108 S1).
 */
final readonly class PriceBasisCard
{
    public const string NOT_CHANGED = 'Základ cen v ceníku se nezměnil: ';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string ALONE = 'základ cen pošli samotný, bez položky a jejích změn; položku uprav dalším voláním.';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string MEANING = 'Po souhlasu zůstanou čísla v ceníku stejná, změní se jen jejich význam: budou to ceny %s. '
        .'Koncepty faktur se spočítají podle nového základu hned, koncepty nabídek až při další úpravě; koncept nabídky odeslaný beze změny půjde s částkou, jakou má teď. '
        .'Než rozpracovaný koncept pošleš, ověř si částku s řemeslníkem. Odeslané nabídky a vystavené doklady zůstanou, jak jsou. Řekni to řemeslníkovi. '
        .'Položky, které čekají na uložení do ceníku, po jeho souhlasu navrhni uložit znovu, už s novým základem.';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string WITHDRAWN = 'Základ cen v ceníku se nemění, ceny v ceníku už jsou %s. Čekající kartu se změnou základu jsem stáhla; řekni řemeslníkovi, že to zůstává, jak je.';

    private const string FAILED = 'Návrh nešel založit';

    public function __construct(private CommandCards $cards, private SetPriceBasisCommand $command) {}

    /** Karta základu `$basis` (jméno modulu z {@see PriceBases}), nebo proč nevznikla. */
    public function raise(ToolCall $call, ToolRun $run, string $basis): ToolOutcome
    {
        $withdraw = [];
        $outcome = $this->cards->raise($call, $run, function () use ($basis, $run, &$withdraw): Deferral|ToolOutcome {
            $subject = app(TurnSubjects::class)->proposalSubjectOf($run->turn);
            $input = ['price_basis' => $basis, 'expected_version' => Company::current()->version];
            try {
                $this->command->validate($input, $subject);
            } catch (Rejection $rejection) {
                if ($rejection->reasonCode === SetPriceBasis::UNCHANGED) {
                    $withdraw = CommandCards::pending($subject, SetPriceBasisCommand::NAME, [])->map(fn (Proposal $card): string => $card->id)->values()->all();
                }

                return ToolOutcome::error(self::NOT_CHANGED.$rejection->getMessage());
            }

            return new Deferral($subject, (string) $this->command->text($input), new CommandCall(SetPriceBasisCommand::NAME, $input));
        }, self::FAILED, [], cardInResult: true);

        return $withdraw === [] ? self::withMeaning($outcome, $basis) : $this->withdrawn($run, $withdraw, $basis);
    }

    private static function withMeaning(ToolOutcome $outcome, string $basis): ToolOutcome
    {
        return $outcome->isError ? $outcome : $outcome->saying($outcome->text.' '.sprintf(self::MEANING, self::spoken($basis)));
    }

    /** @param  array<int, string>  $cardIds */
    private function withdrawn(ToolRun $run, array $cardIds, string $basis): ToolOutcome
    {
        $said = sprintf(self::WITHDRAWN, self::spoken($basis));
        $outcome = new ToolOutcome($said);
        foreach ($cardIds as $cardId) {
            $outcome = $this->cards->withdrawn($run, $cardId, $said) ?? $outcome;
            if ($outcome->isError) {
                return $outcome;
            }
        }

        return $outcome;
    }

    private static function spoken(string $basis): string
    {
        return PriceBases::registered()->get($basis)->spoken();
    }
}
