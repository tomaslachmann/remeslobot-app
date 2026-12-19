<?php

namespace App\Domain\Assistant\Subjects\Conversation;

use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Types\ProposalWording;
use App\Domain\Proposals\Withdrawals\WithdrawalReasons;

/**
 * Co karta-nástupce (`supersedes_id`) nahradila, jako fakt výsledku karty `replaces` (#1717, #2055): předchůdce
 * (`card_id`), jeho znění (`text`, jak ho dá {@see ProposalWording}) a proč a kdo ho nahradil, když to říká modul důvodu
 * stažení ({@see WithdrawalReasons::replacementOf()}). Bára tak ví, že nové znění není omyl, a kontrola odpovědi má
 * staré znění ve vstupu tahu jako oporu. Data, ne věta za řemeslníka (ADR 0049 zásada 5); podle druhu se nevětví.
 * Čte ve firmě z kontextu volajícího.
 */
final readonly class ReplacedCards
{
    public function __construct(private ProposalWording $wording, private WithdrawalReasons $withdrawals) {}

    /**
     * Předchůdci karet `$cards` jedním dotazem.
     *
     * @param  list<Proposal>  $cards
     * @return array<string, array<string, mixed>> `replaces` podle ID nástupce; karta bez předchůdce chybí
     */
    public function of(array $cards): array
    {
        $ids = array_values(array_unique(array_filter(array_map(fn (Proposal $card) => $card->supersedes_id, $cards))));
        $predecessors = [];
        foreach ($ids === [] ? [] : Proposal::query()->whereKey($ids)->get() as $predecessor) {
            $predecessors[strtolower($predecessor->id)] = $predecessor;
        }
        $replaced = [];
        foreach ($cards as $card) {
            $prior = $predecessors[strtolower((string) $card->supersedes_id)] ?? null;
            if ($prior !== null) {
                $replaced[$card->id] = array_filter([
                    'card_id' => $prior->id,
                    'text' => $this->wording->of($prior),
                    ...$this->withdrawals->replacementOf($prior),
                ], fn (mixed $value) => $value !== null);
            }
        }

        return $replaced;
    }
}
