<?php

namespace App\Domain\Documents\VatRates;

use App\Domain\Actions\Rejection;
use App\Support\Time\LocalDate;
use Illuminate\Support\Facades\DB;

/**
 * Sazby DPH s platností (tabulka `vat_rates`, ADR 0039). Výběr sazby je čistý; databázi čte jen
 * {@see fromTable()}, takže výpočet dostane sazby jako vstup.
 *
 * @phpstan-type VatRate array{code: string, rate_bp: int, valid_from: string, valid_until: string|null}
 */
final readonly class VatRateSchedule
{
    /**
     * @param  list<VatRate>  $rates  `valid_until` je první den, kdy sazba už neplatí; `null` platí dál
     */
    public function __construct(private array $rates) {}

    public static function fromTable(): self
    {
        /** @var list<VatRate> $rates */
        $rates = DB::table('vat_rates')
            ->selectRaw('code, rate_bp, lower(valid_during)::text as valid_from, upper(valid_during)::text as valid_until')
            ->get()
            ->map(fn (object $rate) => (array) $rate)
            ->all();

        return new self($rates);
    }

    /**
     * Kódy sazeb, které tabulka zná, bez ohledu na platnost, podle abecedy.
     *
     * @return list<string>
     */
    public function codes(): array
    {
        $codes = array_values(array_unique(array_column($this->rates, 'code')));
        sort($codes);

        return $codes;
    }

    /**
     * Sazba v basis pointech platná v daný den.
     *
     * @throws Rejection když sazba s tímto kódem v ten den neplatí
     */
    public function rateBp(string $code, LocalDate $on): int
    {
        foreach ($this->rates as $rate) {
            if ($rate['code'] === $code
                && LocalDate::fromString($rate['valid_from'])->compare($on) <= 0
                && ($rate['valid_until'] === null || $on->compare(LocalDate::fromString($rate['valid_until'])) < 0)) {
                return $rate['rate_bp'];
            }
        }

        throw new Rejection('vat_rate_not_found', 'Sazba DPH pro tento den plnění neplatí.', ['vat_code' => $code, 'taxable_date' => (string) $on]);
    }
}
