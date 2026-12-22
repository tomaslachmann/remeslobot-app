<?php

namespace App\Domain\Proposals\Withdrawals\PhotoPrices;

use App\Domain\PriceList\Photos\PhotoPrices;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Withdrawals\WithdrawalReason;

/**
 * Čekající karta položek z fotky se stáhla, protože řemeslník ceny na ní zpochybnil a z dokladu nejde poznat, jak je
 * přepočítat (#63, {@see PhotoPrices}). Fakt výsledku `photo_prices_unclear` řekne Báře, co chybí (`missing`), a podle
 * čeho ceny položek teď jsou (`price_basis`, `vat_code`; `null` = jak je uvádí doklad). Řemeslník o položkách nerozhodl,
 * potvrdí se pak zase společně na jedné kartě.
 *
 * @phpstan-import-type SaidPrices from PhotoPrices
 */
final readonly class UnclearPhotoPricesWithdrawal implements WithdrawalReason
{
    public const string NAME = 'photo_prices_unclear';

    public function name(): string
    {
        return self::NAME;
    }

    /**
     * @param  list<string>  $missing
     * @param  SaidPrices  $said
     * @return array{reason: string, facts: array<string, mixed>}
     */
    public static function of(array $missing, array $said): array
    {
        return ['reason' => self::NAME, 'facts' => ['missing' => $missing, ...$said]];
    }

    public function facts(Proposal $card, array $facts): array
    {
        return [self::NAME => $facts];
    }
}
