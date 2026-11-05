<?php

namespace Tests\Support\Documents;

use App\Domain\Documents\Totals\ComputedTotals;
use App\Domain\Documents\Totals\DocumentTotals;
use App\Domain\Documents\Totals\PaymentMethod;
use App\Domain\Documents\Totals\PriceBasis;
use App\Domain\Documents\Totals\TotalsLine;
use App\Domain\Documents\Vat\Rates\VatRateSchedule;
use App\Support\Time\LocalDate;

/**
 * Golden fixtures součtů v `tests/Fixtures/DocumentTotals` (částky v haléřích, ADR 0039). Tytéž
 * soubory použijí i náhled `Totals::preview` (#115) a `MeasurementTotals` (#60).
 *
 * @phpstan-type GoldenLine array{quantity: string, unit_price: int, vat_mode: string, vat_code: string|null}
 * @phpstan-type GoldenInput array{price_basis: string, taxable_date: string, payment_method: string, rates: list<array{code: string, rate_bp: int, valid_from: string, valid_until: string|null}>, lines: list<GoldenLine>}
 * @phpstan-type GoldenCase array{case: string, note: string, input: GoldenInput, expected: array<string, mixed>}
 */
final class GoldenTotals
{
    /**
     * Všechny fixtures podle jména souboru.
     *
     * @return array<string, GoldenCase>
     */
    public static function all(): array
    {
        $cases = [];

        foreach (glob(dirname(__DIR__, 2).'/Fixtures/DocumentTotals/*.json') ?: [] as $file) {
            /** @var GoldenCase $case */
            $case = json_decode((string) file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
            $cases[basename($file, '.json')] = $case;
        }

        return $cases;
    }

    /** @param  GoldenInput  $input */
    public static function compute(array $input): ComputedTotals
    {
        return DocumentTotals::compute(
            lines: array_map(fn (array $line) => new TotalsLine($line['quantity'], $line['unit_price'], $line['vat_mode'], $line['vat_code']), $input['lines']),
            priceBasis: PriceBasis::from($input['price_basis']),
            taxableDate: LocalDate::fromString($input['taxable_date']),
            paymentMethod: PaymentMethod::from($input['payment_method']),
            rates: new VatRateSchedule($input['rates']),
        );
    }
}
