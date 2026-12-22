<?php

namespace App\Domain\PriceList\Photos;

use App\Domain\Actions\Rejection;
use App\Domain\Company\Company;
use App\Domain\Documents\PriceBases\Gross\GrossBasis;
use App\Domain\Documents\Totals\DocumentTotals;
use App\Domain\Documents\Totals\LineItem;
use App\Domain\Documents\Totals\PaymentMethod;
use App\Domain\Documents\VatModes\Standard\StandardMode;
use App\Domain\Documents\VatRates\VatRateSchedule;
use App\Support\Time\LocalDate;

/**
 * Ceny z fotky v základu ceny firmy (#63, zakladatel 22. 12. 2026: „Přepočítat, nejasné se zeptat (Doporučeno)“).
 * Přepočet je jednotková cena z {@see DocumentTotals} sazbou platnou v den dokladu, žádný vlastní vzorec. Základ firmy
 * je její `price_basis`; neplátce DPH nepřipočítá, takže jeho cena je cena s DPH (stejně jako u účtenky,
 * `CompanyPrices::fromVatInclusive()`) a sazbu nemá.
 *
 * Co z dokladu nejde poznat, vrátí v `missing` a ceny nevydá: naslepo se neuloží nic, ani část fotky. Co řekl
 * řemeslník o základu, má přednost před dokladem; sazba od něj platí pro řádky, kde ji doklad nemá.
 *
 * @phpstan-import-type PhotoLine from PricePhotoReader
 * @phpstan-import-type PhotoReading from PricePhotoReader
 *
 * @phpstan-type PricedLine array{name: string, unit: string, unit_price: int, vat_code: ?string}
 */
final class PhotoPrices
{
    public const string BASIS = 'price_basis';

    public const string RATE = 'vat_code';

    /** Kódy sazeb, které řádek ceníku smí mít. */
    public const array RATES = ['standard', 'reduced'];

    /**
     * Volá se ve firmě z kontextu.
     *
     * @param  PhotoReading  $reading
     * @return array{items: array<int, PricedLine>, missing: list<string>} položky pod pořadím řádku na fotce
     *
     * @throws Rejection když je přepočtená částka mimo rozsah
     */
    public static function of(array $reading, ?string $saidBasis, ?string $saidRate): array
    {
        $company = Company::current();
        $rates = VatRateSchedule::fromTable();
        $on = $reading['issued_on'] === null ? $company->today() : LocalDate::fromString($reading['issued_on']);
        $target = $company->vat_payer ? $company->price_basis : (new GrossBasis)->name();
        $basis = $saidBasis ?? $reading['price_basis'];
        if ($basis === PricePhotoReader::NO_VAT) {
            // Cena neplátce je pro neplátce rovnou jeho cena; plátce musí říct, jestli ji teď myslí s DPH, nebo bez.
            $basis = $company->vat_payer ? null : $target;
        }
        $needsRate = $company->vat_payer || $basis !== $target;
        $items = $missing = [];
        foreach ($reading['lines'] as $index => $line) {
            if ($line['name'] === null || $line['unit'] === null || $line['unit_price'] === null) {
                continue;
            }
            $rate = self::rateOf($line['vat_percent'], $on, $rates) ?? $saidRate;
            if ($basis === null) {
                $missing[self::BASIS] = true;
            }
            if ($needsRate && $rate === null) {
                $missing[self::RATE] = true;
            }
            if ($basis === null || ($needsRate && $rate === null)) {
                continue;
            }
            $items[$index] = [
                'name' => $line['name'],
                'unit' => $line['unit'],
                'unit_price' => $basis === $target ? $line['unit_price'] : self::converted($line['unit_price'], $basis, $target, (string) $rate, $on, $rates),
                'vat_code' => $company->vat_payer ? $rate : null,
            ];
        }

        return ['items' => $missing === [] ? $items : [], 'missing' => array_keys($missing)];
    }

    /**
     * Cena za jednotku v základu `$target`, jak ji pro položku dokladu uvádí {@see DocumentTotals}.
     *
     * @throws Rejection
     */
    private static function converted(int $price, string $basis, string $target, string $rate, LocalDate $on, VatRateSchedule $rates): int
    {
        $line = DocumentTotals::compute([new LineItem('1', $price, (new StandardMode)->name(), $rate)], $basis, $on, PaymentMethod::Cashless, $rates)->lines[0];

        return $target === (new GrossBasis)->name() ? $line['unit_price_gross'] : $line['unit_price_net'];
    }

    /** Kód sazby, která v den dokladu měla `$percent` procent; `null`, když taková není. */
    private static function rateOf(int|float|null $percent, LocalDate $on, VatRateSchedule $rates): ?string
    {
        foreach ($percent === null ? [] : self::RATES as $code) {
            try {
                if ($rates->rateBp($code, $on) === (int) round($percent * 100)) {
                    return $code;
                }
            } catch (Rejection) {
                // Sazba v ten den neplatila.
            }
        }

        return null;
    }
}
