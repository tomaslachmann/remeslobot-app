<?php

use App\Domain\Actions\Rejection;
use App\Domain\Documents\Totals\DocumentTotals;
use App\Domain\Documents\Totals\LineItem;
use App\Domain\Documents\Totals\PaymentMethod;
use App\Domain\Documents\VatModes\VatModes;
use App\Domain\Documents\VatRates\VatRateSchedule;
use App\Domain\Quotes\Content\QuoteLine;
use App\Domain\Quotes\Discount\AppliedDiscount;
use App\Domain\Quotes\Discount\Kinds\Amount\AmountDiscount;
use App\Domain\Quotes\Discount\Targets\Whole\WholeQuote;
use App\Support\Time\LocalDate;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Sleva z nabídky je řádek nabídky (zakladatel 27. 12. 2026, #2444): verze si drží, co řemeslník řekl (`discounts`),
 * a řádek slevy má vlastní původ `discount` a zápornou částku.
 *
 * Neodeslané verze, kterým sleva v procentech před #2444 snížila ceny položek (`price_before_discount`), se převedou:
 * položky dostanou zpět cenu před slevou a rozdíl nese řádek slevy v korunách v každé sazbě DPH, takže rekapitulace
 * i částka k zaplacení zůstanou na haléř stejné. Kolik procent to bylo, verze neuložila, proto je sleva v korunách.
 * Odeslané verze se nemění.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("alter table quote_revisions add column discounts jsonb not null default '[]'");
        // Klíč řádku: číslo položky stálé v celé nabídce, kterým se drží sleva na položku. Dosavadní verze žádné spojení
        // položek mezi sebou nemají, takže klíčem je pořadí položky ve verzi: položka na témže místě v jiné verzi téže
        // nabídky má týž klíč (přijaté omezení: kde se pořadí mezi verzemi změnilo, klíče na tutéž položku nesedí;
        // slevu na položku žádná taková verze nemá). Nové klíče pokračují za nejvyšším.
        DB::statement('alter table quotes add column last_line_key integer not null default 0');
        DB::statement('alter table quote_lines add column line_key integer');
        DB::statement('alter table quote_lines disable trigger quote_line_immutable');
        DB::statement('update quote_lines set line_key = position');
        DB::statement('alter table quote_lines enable trigger quote_line_immutable');
        DB::statement('update quotes set last_line_key = coalesce((select max(l.line_key) from quote_lines l join quote_revisions r on r.id = l.revision_id where r.quote_id = quotes.id), 0)');
        DB::statement('alter table quote_lines add constraint quote_lines_line_key_unique unique (company_id, revision_id, line_key)');
        DB::statement('alter table quote_lines drop constraint quote_lines_origin_check');
        DB::statement("alter table quote_lines add constraint quote_lines_origin_check check (origin in ('price_list', 'measurement', 'said', 'discount'))");
        DB::statement("alter table quote_lines add constraint quote_lines_discount_check check (origin <> 'discount' or (unit_price < 0 and price_list_item_id is null and not vat_estimated))");
        DB::statement("alter table quote_lines add constraint quote_lines_line_key_check check ((origin = 'discount') = (line_key is null))");

        /** @var list<array{id: string, quote_id: string, company_id: string, price_basis: string, currency: string, taxable_date: string, payment_method: string, totals: string}> $drafts */
        $drafts = DB::table('quote_revisions')->whereNull('sent_at')
            ->whereIn('id', DB::table('quote_lines')->whereNotNull('price_before_discount')->select('revision_id'))
            ->get(['id', 'quote_id', 'company_id', 'price_basis', 'currency', 'taxable_date', 'payment_method', 'totals'])
            ->map(fn (object $row): array => (array) $row)->values()->all();
        foreach ($drafts as $draft) {
            $this->convert($draft);
        }
    }

    public function down(): void
    {
        if (DB::table('quote_lines')->where('origin', 'discount')->exists()) {
            throw new RuntimeException('Nabídky mají řádky slev; bez nich by součty verzí neseděly, migraci nejde vrátit.');
        }
        DB::statement('alter table quote_lines drop constraint quote_lines_line_key_check');
        DB::statement('alter table quote_lines drop column line_key');
        DB::statement('alter table quotes drop column last_line_key');
        DB::statement('alter table quote_lines drop constraint quote_lines_discount_check');
        DB::statement('alter table quote_lines drop constraint quote_lines_origin_check');
        DB::statement("alter table quote_lines add constraint quote_lines_origin_check check (origin in ('price_list', 'measurement', 'said'))");
        DB::statement('alter table quote_revisions drop column discounts');
    }

    /**
     * Vrátí položkám neodeslané verze cenu před slevou a rozdíl zapíše jako řádky slevy. Nabídce posune verzi: čekající
     * karta „Poslat nabídku?“ má v náhledu ještě snížené ceny a úprava z ní by slevu zapsala podruhé, takhle ji server
     * odmítne jako zastaralou. Verzi, kterou nejde spočítat nebo zapsat, nechá, jak je (se sníženými cenami), a nasazení neshodí.
     *
     * @param  array{id: string, quote_id: string, company_id: string, price_basis: string, currency: string, taxable_date: string, payment_method: string, totals: string}  $draft
     */
    private function convert(array $draft): void
    {
        /** @var list<array{quantity: string, unit_price: int, price_before_discount: int|null, vat_mode: string, vat_code: string|null, vat_rate_bp: int}> $rows */
        $rows = DB::table('quote_lines')->where('revision_id', $draft['id'])->orderBy('position')
            ->get(['quantity', 'unit_price', 'price_before_discount', 'vat_mode', 'vat_code', 'vat_rate_bp'])
            ->map(fn (object $row): array => (array) $row)->values()->all();
        try {
            $items = [];
            $rates = [];
            $groups = [];
            foreach ($rows as $row) {
                $before = new LineItem($row['quantity'], $row['price_before_discount'] ?? $row['unit_price'], $row['vat_mode'], $row['vat_code']);
                $items[] = $before;
                if ($row['vat_code'] !== null) {
                    $rates[$row['vat_code']] = ['code' => $row['vat_code'], 'rate_bp' => $row['vat_rate_bp'], 'valid_from' => $draft['taxable_date'], 'valid_until' => null];
                }
                $key = "{$row['vat_mode']}|{$row['vat_code']}";
                $lowered = $before->amount() - (new LineItem($row['quantity'], $row['unit_price'], $row['vat_mode'], $row['vat_code']))->amount();
                $groups[$key] = ['mode' => $row['vat_mode'], 'code' => $row['vat_code'], 'rate' => $row['vat_rate_bp'], 'amount' => ($groups[$key]['amount'] ?? 0) + $lowered];
            }
            // Skupina sazby, ve které sleva nic nesnížila, řádek slevy nemá.
            $groups = array_filter($groups, fn (array $group): bool => $group['amount'] > 0);
            // Rozdíl je v tom, v čem jsou ceny položek: bez DPH u cen bez DPH, jinak v částce k zaplacení.
            $stored = json_decode($draft['totals'], true, flags: JSON_THROW_ON_ERROR);
            $taxed = is_array($stored) && ($stored['vat'] ?? 0) !== 0;
            $discount = $groups === [] ? null : new AppliedDiscount(new AmountDiscount(array_sum(array_column($groups, 'amount')), beforeVat: $taxed && $draft['price_basis'] === 'net'), new WholeQuote);
            $lines = [];
            foreach ($groups as $group) {
                $items[] = new LineItem('1.000', -$group['amount'], $group['mode'], $group['code']);
                // Sleva ve víc sazbách má sazbu v názvu, jako ji píše zápis verze (`DiscountLines`).
                $mode = VatModes::registered()->get($group['mode']);
                $rate = count($groups) > 1 ? $mode->printedRate($group['rate']) ?? $mode->printedLabel() : null;
                $lines[] = [
                    'id' => (string) Str::uuid7(),
                    'company_id' => $draft['company_id'],
                    'revision_id' => $draft['id'],
                    'position' => count($rows) + count($lines) + 1,
                    'name' => $discount?->title($taxed, rate: $rate) ?? '',
                    'quantity' => '1.000',
                    'unit' => 'lump_sum',
                    'unit_price' => -$group['amount'],
                    'currency' => $draft['currency'],
                    'vat_code' => $group['code'],
                    'vat_mode' => $group['mode'],
                    'vat_rate_bp' => $group['rate'],
                    'origin' => QuoteLine::DISCOUNT,
                ];
            }
            $totals = DocumentTotals::compute($items, $draft['price_basis'], LocalDate::fromString($draft['taxable_date']), PaymentMethod::from($draft['payment_method']), new VatRateSchedule(array_values($rates)));
            // Zápis jednoho konceptu je celek (savepoint): co neprojde omezeními tabulky, se vrátí a koncept zůstane.
            DB::transaction(function () use ($draft, $discount, $lines, $totals): void {
                DB::table('quote_lines')->where('revision_id', $draft['id'])->whereNotNull('price_before_discount')
                    ->update(['unit_price' => DB::raw('price_before_discount'), 'price_before_discount' => null]);
                if ($discount === null) {
                    return;
                }
                DB::table('quotes')->where('id', $draft['quote_id'])->increment('version');
                DB::table('quote_lines')->insert($lines);
                DB::table('quote_revisions')->where('id', $draft['id'])->update([
                    'totals' => json_encode($totals->toArray(), JSON_THROW_ON_ERROR),
                    'discounts' => json_encode([$discount->data()], JSON_THROW_ON_ERROR),
                ]);
            });
        } catch (Rejection|InvalidArgumentException|JsonException|ValueError|QueryException $failure) {
            Log::warning('Koncept nabídky se slevou zapsanou po staru nejde převést na řádek slevy, zůstává beze změny.', ['revision_id' => $draft['id'], 'reason' => $failure->getMessage()]);
        }
    }
};
