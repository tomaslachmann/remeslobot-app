<?php

namespace App\Domain\Proposals\Withdrawals\PriceBasis;

use App\Domain\Proposals\Commands\SetPriceBasis\SetPriceBasisCommand;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Withdrawals\WithdrawalReason;

/**
 * Čekající karta ceníku se stáhla, protože řemeslník změnil základ cen (#526, review #2113 S1): její věta říkala cenu
 * podle starého základu („… bez DPH, DPH 21 %?“) a s novým by podepsal neplatnou větu ({@see SetPriceBasisCommand}).
 * Fakt výsledku `price_basis_changed` řekne Báře položku (`item`) a jak teď ceny v ceníku platí (`prices`, „s DPH“);
 * kartu „Uložit do ceníku?“ pak založí znovu s novým základem. Kód větu za řemeslníka nepíše (ADR 0049 zásada 5);
 * o kartě Bára nemluví, jen o tom, co platí.
 */
final readonly class PriceBasisWithdrawal implements WithdrawalReason
{
    public const string NAME = 'price_basis_changed';

    public function name(): string
    {
        return self::NAME;
    }

    /**
     * Důvod stažení karty položky `$item`, když ceny v ceníku teď platí `$prices` („s DPH“, „bez DPH“).
     *
     * @return array{reason: string, facts: array<string, mixed>}
     */
    public static function of(?string $item, string $prices): array
    {
        return ['reason' => self::NAME, 'facts' => ['item' => $item, 'prices' => $prices]];
    }

    public function facts(Proposal $card, array $facts): array
    {
        return [self::NAME => $facts];
    }
}
