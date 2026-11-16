<?php

namespace App\Domain\Ai\Internal\Spending\Rates;

use App\Support\Time\LocalDate;
use Illuminate\Support\Facades\DB;

/**
 * Uložené denní kurzy USD (`usd_exchange_rates`, #1117). Aplikace kurz jen připisuje, nemění.
 */
final class UsdRates
{
    private const string TABLE = 'usd_exchange_rates';

    /**
     * Uloží kurz pro jeho den platnosti. Den, který už kurz má, se nemění: opakované stažení téhož
     * lístku nic nezdvojí ani nepřepíše. Vrátí, jestli řádek přibyl.
     */
    public function store(UsdRate $rate): bool
    {
        return DB::table(self::TABLE)->insertOrIgnore([
            'valid_on' => (string) $rate->validOn,
            'amount' => $rate->amount,
            'rate_millicrowns' => $rate->rateMillicrowns,
        ]) === 1;
    }

    /** Kurz platný pro `$day`: jeho vlastní, jinak poslední známý před ním, nebo žádný. */
    public function effectiveOn(LocalDate $day): ?UsdRate
    {
        $row = DB::table(self::TABLE)
            ->where('valid_on', '<=', (string) $day)
            ->orderByDesc('valid_on')
            ->first(['valid_on', 'amount', 'rate_millicrowns']);

        return $row === null ? null : new UsdRate(
            LocalDate::fromString(self::text($row->valid_on)),
            self::number($row->amount),
            self::number($row->rate_millicrowns),
        );
    }

    private static function text(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }

    private static function number(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }
}
