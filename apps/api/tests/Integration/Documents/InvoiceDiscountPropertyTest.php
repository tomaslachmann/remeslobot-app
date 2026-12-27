<?php

use App\Domain\Actions\Rejection;
use App\Domain\Documents\Drafts\DraftLine;
use App\Domain\Documents\Issuance\DocumentContent;
use App\Domain\Documents\Totals\DocumentTotals;
use App\Domain\Documents\Totals\LineItem;
use App\Domain\Documents\Totals\PaymentMethod;
use App\Domain\Documents\VatRates\VatRateSchedule;
use App\Domain\Quotes\Content\QuoteContent;
use App\Domain\Quotes\Content\QuoteLine;
use App\Domain\Quotes\Discount\AppliedDiscount;
use App\Domain\Quotes\Discount\Kinds\Amount\AmountDiscount;
use App\Domain\Quotes\Discount\Kinds\Percent\PercentDiscount;
use App\Domain\Quotes\Discount\Targets\Item\QuoteItem;
use App\Domain\Quotes\Discount\Targets\Whole\WholeQuote;
use App\Domain\Units\Unit;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\LocalDate;
use Tests\Support\CleanDatabase;
use Tests\Support\Documents\DiscountedInvoices;

/*
 * Peníze faktury se slevou na náhodných dokladech (#2563): 4 500 nabídek s pevným semínkem (plátce bez DPH i s DPH,
 * neplátce; 1 až 5 položek ve dvou sazbách, desetinná množství, haléřové ceny; 1 až 4 slevy v procentech i korunách,
 * z celé nabídky i na položku; převodem i hotově). Pro každou, kterou výpočet nabídky přijme:
 *
 * 1. faktura z jejích položek a slev má stejné řádky a součty jako nabídka, na haléř (týž výpočet, žádná kopie);
 * 2. základ, DPH i celkem faktury jsou součty jejích řádků a skupin rekapitulace;
 * 3. dobropis celé faktury (každý řádek celý, jak ho počítá `CreditNoteContent`) je její zrcadlo po řádcích,
 *    po sazbách i v částce k úhradě.
 *
 * Běží přes skutečné ocenění konceptu (`DocumentContent::priced`) a výpočet opravy (`DocumentTotals::correction`);
 * zápis do databáze a vystavení hlídá `InvoiceDiscountTest`.
 */

uses(CleanDatabase::class);

it('4 500 náhodných nabídek se slevou (přes 3 000 jich výpočet přijme): faktura vyjde jako nabídka a dobropis celé faktury je její zrcadlo', function () {
    mt_srand(256317);
    $companies = ['net' => DiscountedInvoices::company(true), 'gross' => DiscountedInvoices::company(true, 'gross'), 'none' => DiscountedInvoices::company(false)];
    $date = LocalDate::fromString('2026-11-05');
    $priced = 0;
    $discounted = 0;
    $deviations = [];

    for ($case = 0; $case < 4500; $case++) {
        $kind = ['net', 'gross', 'none'][$case % 3];
        $method = mt_rand(0, 3) === 0 ? PaymentMethod::Cash : PaymentMethod::Cashless;
        $count = mt_rand(1, 5);
        $lines = [];
        for ($i = 0; $i < $count; $i++) {
            $quantity = mt_rand(0, 1) === 1 ? mt_rand(1, 30).'.000' : mt_rand(0, 9).'.'.str_pad((string) mt_rand(1, 999), 3, '0', STR_PAD_LEFT);
            $price = mt_rand(0, 4) === 0 ? mt_rand(1, 300) : mt_rand(100, 500000);
            $code = $kind === 'none' ? null : ['standard', 'reduced'][mt_rand(0, 1)];
            $lines[] = new QuoteLine("Položka {$i}", $quantity, Unit::Piece, $price, $kind === 'none' ? 'non_payer' : 'standard', $code, 'said', key: $i + 1);
        }
        $discounts = [];
        for ($d = mt_rand(1, 4); $d > 0; $d--) {
            $type = mt_rand(0, 3);
            $discount = $type === 0
                ? new PercentDiscount([mt_rand(1, 3000), mt_rand(1, 9900)][mt_rand(0, 1)])
                : new AmountDiscount(mt_rand(0, 3) === 0 ? mt_rand(1, 300) : mt_rand(100, 300000), beforeVat: $type === 3);
            $discounts[] = new AppliedDiscount($discount, mt_rand(0, 1) === 0 ? new QuoteItem(mt_rand(1, $count)) : new WholeQuote);
        }

        $problems = CompanyContext::run($companies[$kind]->id, function () use ($lines, $discounts, $kind, $date, $method, &$priced, &$discounted) {
            try {
                [$quoteRows, $quoteTotals] = (new QuoteContent($lines, $kind === 'gross' ? 'gross' : 'net', (string) $date, null, $method, $discounts))->priced();
            } catch (Rejection) {
                // Sleva větší než cena a podobně: nabídka sama nevznikne, není co fakturovat.
                return [];
            }
            $priced++;
            $draft = array_map(fn (QuoteLine $line) => new DraftLine($line->name, $line->quantity, $line->unit, $line->unitPrice, $line->vatCode, $line->origin, key: $line->key), $lines);
            $invoice = DocumentContent::priced($draft, $date, $method, $discounts);
            $content = $invoice->content();
            $totals = $invoice->totals->toArray();
            $discounted += count($content) > count($lines) ? 1 : 0;
            $problems = [];

            $row = fn (array $line): array => [$line['name'], $line['quantity'], $line['unit_price'], $line['vat_code'], $line['origin'], $line['line_key']];
            if (array_map($row, $content) !== array_map(fn (QuoteLine $line) => [$line->name, $line->quantity, $line->unitPrice, $line->vatCode, $line->origin, $line->key], $quoteRows)) {
                $problems[] = 'řádky faktury nejsou řádky nabídky';
            }
            if ($totals !== $quoteTotals->toArray()) {
                $problems[] = 'součty faktury nejsou součty nabídky';
            }
            foreach (['base', 'vat', 'total'] as $field) {
                if (array_sum(array_column($totals['lines'], $field)) !== $totals[$field] || array_sum(array_column($totals['recap'], $field)) !== $totals[$field]) {
                    $problems[] = "{$field} není součet řádků a rekapitulace";
                }
            }

            $before = array_map(fn (array $line) => new LineItem($line['quantity'], $line['unit_price'], $line['vat_mode'], $line['vat_code']), $content);
            // Oprava celého řádku: záporné množství, částka je rozdíl nuly a částky řádku.
            $mirror = array_map(fn (LineItem $item) => new LineItem(bcmul($item->quantity, '-1', 3), $item->unitPrice, $item->vatMode, $item->vatCode, -$item->amount()), $before);
            $credit = DocumentTotals::correction($before, $mirror, $invoice->priceBasis, $date, $method, VatRateSchedule::fromTable())->toArray();
            $amounts = fn (array $rows, int $sign): array => array_map(fn (array $entry): array => array_map(fn (int $amount): int => $sign * $amount, array_intersect_key($entry, array_flip(['amount', 'base', 'vat', 'total']))), $rows);
            if ($amounts($credit['lines'], 1) !== $amounts($totals['lines'], -1)) {
                $problems[] = 'dobropis není zrcadlo po řádcích';
            }
            $bySlot = fn (array $recap, int $sign): array => array_column(array_map(fn (array $entry): array => ["{$entry['vat_mode']}|{$entry['vat_rate_bp']}", [$sign * $entry['base'], $sign * $entry['vat'], $sign * $entry['total']]], $recap), 1, 0);
            if ($bySlot($credit['recap'], 1) != $bySlot($totals['recap'], -1)) {
                $problems[] = 'dobropis není zrcadlo po sazbách';
            }
            foreach (['base', 'vat', 'total', 'cash_rounding', 'payable'] as $field) {
                if ($credit[$field] !== -$totals[$field]) {
                    $problems[] = "dobropis není zrcadlo v {$field}";
                }
            }

            return $problems;
        });
        if ($problems !== []) {
            $deviations[$case] = $problems;
        }
    }

    expect($deviations)->toBe([])
        // Ať test nehlídá prázdnou množinu: většinu náhodných nabídek výpočet přijme a mají řádek slevy.
        ->and($priced)->toBeGreaterThan(3000)
        ->and([$priced, $discounted])->toBe([$priced, $priced]);
});
