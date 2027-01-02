<?php

use App\Domain\Actions\Rejection;
use App\Domain\Documents\CreditNotes\CreditNoteContent;
use App\Domain\Documents\Document;
use App\Domain\Documents\Drafts\DraftLine;
use App\Domain\Documents\Drafts\FromQuote\DiscountsLeft;
use App\Domain\Documents\Issuance\DocumentContent;
use App\Domain\Documents\Totals\DocumentTotals;
use App\Domain\Documents\Totals\ExactAmount;
use App\Domain\Documents\Totals\LineItem;
use App\Domain\Documents\Totals\PaymentMethod;
use App\Domain\Documents\VatRates\VatRateSchedule;
use App\Domain\Quotes\Content\QuoteContent;
use App\Domain\Quotes\Content\QuoteLine;
use App\Domain\Quotes\Discount\AppliedDiscount;
use App\Domain\Quotes\Discount\Discount;
use App\Domain\Quotes\Discount\DiscountLines;
use App\Domain\Quotes\Discount\Kinds\Amount\AmountDiscount;
use App\Domain\Quotes\Discount\Kinds\Percent\PercentDiscount;
use App\Domain\Quotes\Discount\Targets\Item\QuoteItem;
use App\Domain\Quotes\Discount\Targets\Whole\WholeQuote;
use App\Domain\Units\Unit;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use App\Support\Time\LocalDate;
use Illuminate\Support\Facades\DB;
use Tests\Support\CleanDatabase;
use Tests\Support\Documents\CreditNotes;
use Tests\Support\Documents\DiscountedInvoices;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\Documents\PdfDocuments;
use Tests\Support\Quotes;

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
 *
 * Druhý test jde celou cestou přes databázi (nabídka → faktury po částech → částečné dobropisy). Položky nabídky se náhodně
 * rozdělí na dvě faktury a každá se náhodnými dobropisy vrátí celá:
 *
 * 4. slevu v korunách nese jen jedna faktura, celou: první, na které je její položka (z celé nabídky vůbec první), i když
 *    se položka rozdělí na obě; procenta každá faktura, na které mají položku;
 * 5. u neplátce bez procent z celé nabídky (a se slevami na položky řečenými dřív než z celku) dají obě faktury dohromady nabídku na haléř;
 * 6. dobropis s řečenými částkami vrátí přesně jejich součet s DPH, s částkami řečenými bez DPH základ přesně o ně nižší;
 *    čtvrtina faktur slevu nemá;
 * 7. po každém dobropisu zbývá v každé skupině nezáporná částka, řádek slevy je ve stejném poměru jako jeho cena (na haléř)
 *    a součet dobropisů je na konci minus faktura: základ, DPH, celkem i k úhradě, po sazbách i po řádcích.
 *
 * Třetí test fakturuje náhodné části nabídky, náhodné položky stornuje a fakturuje znovu, dokud není vyfakturované všechno:
 *
 * 8. faktury minus dobropisy dají u neplátce na haléř nabídku; u plátce se liší nejvýš o zaokrouhlení DPH, haléř na doklad
 *    a sazbu; sleva v korunách je na nich dohromady právě jednou celá;
 * 9. totéž platí pro základ, když se na fakturách mění sazby položek a slevy jsou řečené bez DPH.
 */

uses(CleanDatabase::class);

/**
 * Náhodné položky a slevy nabídky plátce bez DPH (`net`), s DPH (`gross`), nebo neplátce (`none`).
 *
 * @return array{non-empty-list<QuoteLine>, non-empty-list<AppliedDiscount>}
 */
function invoiceDiscountRandomQuote(string $kind, int $count): array
{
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

    return [$lines, $discounts];
}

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
        [$lines, $discounts] = invoiceDiscountRandomQuote($kind, mt_rand(1, 5));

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

/** @return array<int, int> kolik ze které slevy nabídky (pořadí od 1) řádky zapsané faktury dávají */
function invoiceDiscountGiven(Document $invoice): array
{
    return array_map(intval(...), DB::connection(Connections::OWNER)->table('document_lines')->where('document_id', $invoice->id)->whereNotNull('discount_no')
        ->groupBy('discount_no')->selectRaw('discount_no, sum(discount_given) as given')->pluck('given', 'discount_no')->all());
}

it('náhodné faktury po částech a částečné dobropisy: koruny jen na první faktuře a dobropisy dají na haléř fakturu', function () {
    mt_srand(256399);
    $companies = ['net' => DiscountedInvoices::company(true), 'gross' => DiscountedInvoices::company(true, 'gross'), 'none' => DiscountedInvoices::company(false)];
    $wanted = 60;
    $deviations = [];
    [$parts, $credits, $given, $compared, $split, $spoken] = [0, 0, 0, 0, 0, 0];

    for ($case = 0; $case < $wanted; $case++) {
        $kind = ['net', 'gross', 'none'][$case % 3];
        $company = $companies[$kind];
        $method = mt_rand(0, 3) === 0 ? PaymentMethod::Cash : PaymentMethod::Cashless;
        [$lines, $discounts] = invoiceDiscountRandomQuote($kind, mt_rand(2, 5));
        $discounts = mt_rand(0, 3) === 0 ? [] : $discounts;
        $content = new QuoteContent($lines, $kind === 'gross' ? 'gross' : 'net', (string) $company->today(), null, $method, $discounts);
        try {
            CompanyContext::run($company->id, fn () => $content->priced());
        } catch (Rejection) {
            continue;
        }
        $quote = DiscountedInvoices::acceptedQuote($company, DocumentDrafts::job($company), $content);
        $cut = mt_rand(1, count($lines) - 1);
        $first = DiscountedInvoices::draft($company, $quote);
        // V části nabídek se položka na řezu rozdělí na obě faktury: část množství na první, zbytek na druhou.
        $thousandths = (int) bcmul($lines[$cut - 1]->quantity, '1000', 0);
        $kept = mt_rand(0, 1) === 0 && $thousandths > 1 ? mt_rand(1, $thousandths - 1) : $thousandths;
        $piece = fn (DraftLine $line, int $quantity): DraftLine => new DraftLine($line->name, bcdiv((string) $quantity, '1000', 3), $line->unit, $line->unitPrice, $line->vatCode, $line->origin, $line->priceListItemId);
        if (! DiscountedInvoices::revise($company, $first, fn (array $all) => [...array_slice($all, 0, $cut - 1), $piece($all[$cut - 1], $kept)])->ok()) {
            // Celá sleva se na první část nevejde: platí odmítnutí, fakturuje se celá nabídka.
            $cut = count($lines);
            $kept = $thousandths;
        }
        $invoices = [DiscountedInvoices::issue($company, $first, $method)];
        if ($cut < count($lines)) {
            $second = DiscountedInvoices::draft($company, $quote);
            $written = DiscountedInvoices::revise($company, $second, fn (array $all) => [...($kept < $thousandths ? [$piece($all[$cut - 1], $thousandths - $kept)] : []), ...array_slice($all, $cut)]);
            if (! $written->ok()) {
                // Sleva na druhou část nevyjde: je větší než její cena, nebo nedá ani haléř. Platí odmítnutí.
                expect([Discount::OVER_PRICE, DiscountLines::NOTHING])->toContain($written->rejectionCode(''));

                continue;
            }
            $invoices[] = DiscountedInvoices::issue($company, $second, $method);
            $parts++;
        }

        $split += $kept < $thousandths ? 1 : 0;
        // Kolik ze které slevy v korunách řádky faktury dávají.
        $once = array_map(fn (Document $invoice): array => array_filter(invoiceDiscountGiven($invoice), fn (int $no): bool => $discounts[$no - 1]->givenOnce(), ARRAY_FILTER_USE_KEY), $invoices);
        // Klíč položky je její pořadí v nabídce; sleva patří celá na první fakturu, na které položka je. Sleva řečená bez DPH patří
        // po sazbách, jak ji rozdělila nabídka, na první fakturu s tou sazbou.
        $first = array_map(fn (QuoteLine $line): string => $line->vatCode ?? '', array_slice($lines, 0, $cut));
        $shares = DB::connection(Connections::OWNER)->table('quote_lines')->where('revision_id', Quotes::load($company, $quote)->accepted_revision_id)->whereNotNull('discount_no')->get(['discount_no', 'vat_code', 'discount_given']);
        $expected = array_map(function (int $part) use ($discounts, $first, $shares, $cut): array {
            $amounts = [];
            foreach (array_filter($discounts, fn (AppliedDiscount $discount): bool => $discount->givenOnce()) as $index => $discount) {
                $amounts[$index + 1] = $discount->splitByRate()
                    ? $shares->filter(fn (object $row): bool => $row->discount_no === $index + 1 && in_array($row->vat_code ?? '', $first, true) === ($part === 0))->sum('discount_given')
                    : ((($discount->target->itemKey() ?? 0) <= $cut) === ($part === 0) ? $discount->discount->value() : 0);
            }

            return array_filter($amounts);
        }, array_keys($invoices));
        $fixed = count(array_filter($discounts, fn (AppliedDiscount $discount) => $discount->givenOnce()));
        $given += $fixed > 0 && count($invoices) === 2 ? 1 : 0;
        if ($once != $expected) {
            $deviations[] = "{$case}: slevy v korunách ".json_encode($once);
        }
        // Procenta z celku se na každé části zaokrouhlí zvlášť. Na části s jedinou položkou má sleva na ni a z celku stejnou šíři
        // a rozhoduje pořadí řečení ({@see DiscountLines}), takže porovnat jde jen nabídky, kde slevy na položky zazněly dřív.
        $order = array_map(fn (AppliedDiscount $discount): bool => $discount->target instanceof WholeQuote, $discounts);
        $sorted = $order;
        sort($sorted);
        // Rozdělená položka se na každé části zaokrouhlí zvlášť.
        $comparable = $kind === 'none' && $kept === $thousandths && $order === $sorted && ! array_any($discounts, fn (AppliedDiscount $discount) => $discount->target instanceof WholeQuote && ! $discount->givenOnce());
        $compared += $comparable && count($invoices) === 2 ? 1 : 0;
        if ($comparable && array_sum(array_map(fn (Document $invoice): int => $invoice->totals['total'], $invoices)) !== Quotes::revision($company, $quote)->totals['total']) {
            $deviations[] = "{$case}: části nedají nabídku";
        }

        foreach ($invoices as $invoice) {
            $sums = [];
            for ($round = 0; $round < 40; $round++) {
                $remaining = CompanyContext::run($company->id, fn () => CreditNoteContent::remaining($invoice));
                // Položka, která po slevě nic nestojí, nic nevrací a sama vrátit nejde.
                $items = array_filter($remaining, fn (array $line): bool => $line['returnable'] > 0);
                if ($items === []) {
                    break;
                }
                // Od pátého dobropisu se vrací všechno, co zbývá, po jedné položce (řečenou částkou je to cena po slevě); do té doby
                // náhodná část náhodných položek.
                $corrections = [];
                $withoutVat = $round < 5 && mt_rand(0, 3) === 0;
                foreach ($items as $position => $line) {
                    $whole = $round >= 5;
                    if ($whole ? $corrections !== [] : mt_rand(0, 1) === 0) {
                        continue;
                    }
                    $thousandths = (int) bcmul($line['quantity'], '1000', 0);
                    // Zbytek po opravě částkou jde vrátit zase jen částkou.
                    $full = (int) ExactAmount::mulDiv((int) DB::connection(Connections::OWNER)->table('document_lines')->where('document_id', $invoice->id)->where('position', $position)->value('unit_price'), $thousandths, 1000);
                    $correction = $full !== $line['amount'] || (! $whole && mt_rand(0, 2) === 0)
                        ? CreditNotes::amount($position, $whole ? $line['returnable'] : mt_rand(1, $line['returnable']))
                        : CreditNotes::quantity($position, $whole ? $line['quantity'] : bcdiv((string) mt_rand(1, $thousandths), '1000', 3));
                    $corrections[] = $withoutVat && $correction['amount'] !== null ? CreditNotes::amountWithoutVat($position, $correction['amount']) : $correction;
                }
                if ($corrections === []) {
                    continue;
                }
                $day = $company->today();
                $made = CompanyContext::run($company->id, function () use ($invoice, $corrections, $day): ?DocumentContent {
                    try {
                        return CreditNoteContent::of($invoice, $corrections, CreditNotes::REASON, 14, $day);
                    } catch (Rejection) {
                        return null;
                    }
                });
                if ($made === null) {
                    // Oprava, která nic nevrací: zbytek faktury po slevě za nulu už vrátit nejde.
                    if ($round >= 5) {
                        break;
                    }

                    continue;
                }
                $credit = PdfDocuments::creditNote($company, $invoice, $corrections, $made->totals->payable);
                $credits++;
                $said = array_column($corrections, 'amount');
                if (! in_array(null, $said, true)) {
                    $spoken++;
                    if ($credit->totals[$withoutVat ? 'base' : 'total'] !== -array_sum($said)) {
                        $deviations[] = "{$case}: řečené částky ".json_encode($said).' se nevrátily přesně';
                    }
                }
                foreach (['base', 'vat', 'total', 'payable'] as $field) {
                    $sums[$field] = ($sums[$field] ?? 0) + $credit->totals[$field];
                }
                foreach ($credit->totals['recap'] as $row) {
                    foreach (['base', 'vat', 'total'] as $field) {
                        $slot = "{$row['vat_mode']}|{$row['vat_rate_bp']}|{$field}";
                        $sums[$slot] = ($sums[$slot] ?? 0) + $row[$field];
                    }
                }
                $groups = [];
                $rows = DiscountedInvoices::rows($company, $invoice->id);
                foreach (CompanyContext::run($company->id, fn () => CreditNoteContent::remaining($invoice)) as $position => $line) {
                    $rate = $invoice->totals['lines'][$position - 1]['vat_rate_bp'];
                    $groups[$rate] = ($groups[$rate] ?? 0) + $line['amount'];
                    if ($rows[$position - 1][3] === QuoteLine::DISCOUNT && ($line['amount'] > 0 || $line['amount'] < $rows[$position - 1][2])) {
                        $deviations[] = "{$case}: řádek slevy {$position} mimo meze";
                    }
                }
                if (min($groups) < 0) {
                    $deviations[] = "{$case}: sazba pod nulou";
                }
            }
            $left = array_sum(array_column(CompanyContext::run($company->id, fn () => CreditNoteContent::remaining($invoice)), 'amount'));
            $expected = array_map(fn (string $field): int => $invoice->totals[$field] + ($sums[$field] ?? 0), ['base', 'vat', 'total', 'payable']);
            if ($left !== 0 || $expected !== [0, 0, 0, 0]) {
                $deviations[] = "{$case}: po dobropisech zbývá {$left} ".json_encode($expected);
            }
            foreach ($invoice->totals['recap'] as $row) {
                foreach (['base', 'vat', 'total'] as $field) {
                    if ($row[$field] + ($sums["{$row['vat_mode']}|{$row['vat_rate_bp']}|{$field}"] ?? 0) !== 0) {
                        $deviations[] = "{$case}: sazba {$row['vat_rate_bp']} nedá {$field}";
                    }
                }
            }
        }
    }
    fwrite(STDERR, "faktur po částech {$parts}, s korunami {$given}, porovnaných s nabídkou {$compared}, rozdělených položek {$split}, dobropisů {$credits}, z toho částkou {$spoken}\n");

    expect($deviations)->toBe([])
        ->and([$parts >= intdiv($wanted, 5), $given >= intdiv($wanted, 12), $credits >= $wanted, $compared > 0, $split > 5, $spoken > 50])->toBe([true, true, true, true, true, true]);
});

it('náhodná storna a nové vyfakturování: když je vyfakturované všechno, faktury minus dobropisy dají nabídku', function (bool $recoded) {
    mt_srand(256302);
    $companies = ['net' => DiscountedInvoices::company(true), 'gross' => DiscountedInvoices::company(true, 'gross'), 'none' => DiscountedInvoices::company(false)];
    $deviations = [];
    $field = $recoded ? 'base' : 'total';
    [$finished, $stornos, $partial, $refusals, $split] = [0, 0, 0, 0, 0];

    for ($case = 0; $case < 120; $case++) {
        $kind = $recoded ? 'net' : ['none', 'net', 'none', 'gross'][$case % 4];
        $company = $companies[$kind];
        [$lines, $discounts] = invoiceDiscountRandomQuote($kind, mt_rand(2, 4));
        // Procenta z celé nabídky se na každé části zaokrouhlí zvlášť a slevy na položky mají být řečené dřív (viz druhý test).
        $discounts = array_values(array_filter($discounts, fn (AppliedDiscount $discount): bool => $discount->givenOnce() || ! $discount->target instanceof WholeQuote));
        if ($kind !== 'none' && $case % 3 === 0) {
            $discounts[] = new AppliedDiscount(new AmountDiscount(mt_rand(100, 20000), beforeVat: true), new WholeQuote);
        }
        // Po opravě sazby sedí s nabídkou základ, a to jen u slev z něj: sleva s DPH ho v jiné sazbě sníží jinak.
        $discounts = array_values(array_filter($discounts, fn (AppliedDiscount $discount): bool => ! $recoded || $discount->discount->meaning() === Discount::WITHOUT_VAT));
        usort($discounts, fn (AppliedDiscount $a, AppliedDiscount $b): int => ($a->target instanceof WholeQuote) <=> ($b->target instanceof WholeQuote));
        $content = new QuoteContent($lines, $kind === 'gross' ? 'gross' : 'net', (string) $company->today(), null, discounts: $discounts);
        try {
            CompanyContext::run($company->id, fn () => $content->priced());
        } catch (Rejection) {
            continue;
        }
        $quote = DiscountedInvoices::acceptedQuote($company, DocumentDrafts::job($company), $content);
        $open = array_column($lines, 'name');
        /** @var list<Document> $invoices */
        $invoices = [];
        $sum = 0;
        $documents = 0;
        // Vyfakturuje položky `$names`; `false`, když se na ně sleva nevejde.
        $bill = function (array $names) use ($recoded, $field, $company, $quote, &$invoices, &$open, &$sum, &$documents, &$refusals): bool {
            $draft = DiscountedInvoices::draft($company, $quote);
            $written = DiscountedInvoices::revise($company, $draft, fn (array $all) => array_map(
                fn (DraftLine $line): DraftLine => new DraftLine($line->name, $line->quantity, $line->unit, $line->unitPrice, $recoded ? ['standard', 'reduced'][mt_rand(0, 1)] : $line->vatCode, $line->origin),
                array_filter($all, fn (DraftLine $line): bool => in_array($line->name, $names, true)),
            ));
            if (! $written->ok()) {
                expect([Discount::OVER_PRICE, DiscountLines::NOTHING])->toContain($written->rejectionCode(''));
                $refusals++;

                return false;
            }
            $invoices[] = $invoice = DiscountedInvoices::issue($company, $draft);
            $open = array_values(array_diff($open, $names));
            $sum += $invoice->totals[$field];
            $documents++;

            return true;
        };
        try {
            for ($round = 0; $round < 4; $round++) {
                $names = array_values(array_filter($open, fn (): bool => mt_rand(0, 1) === 1));
                $names === [] || $bill($names);
                $invoice = $invoices === [] ? null : $invoices[array_rand($invoices)];
                if ($invoice === null) {
                    continue;
                }
                $rows = DiscountedInvoices::rows($company, $invoice->id);
                $left = CompanyContext::run($company->id, fn () => CreditNoteContent::remaining($invoice));
                $back = array_filter($left, fn (array $line, int $position): bool => $line['returnable'] > 0 && $rows[$position - 1][3] !== QuoteLine::DISCOUNT && mt_rand(0, 1) === 1, ARRAY_FILTER_USE_BOTH);
                if ($back === []) {
                    continue;
                }
                $corrections = array_map(fn (array $line, int $position): array => CreditNotes::quantity($position, $line['quantity']), $back, array_keys($back));
                $payable = CompanyContext::run($company->id, fn () => CreditNoteContent::of($invoice, $corrections, CreditNotes::REASON, 14, $company->today()))->totals->payable;
                $sum += PdfDocuments::creditNote($company, $invoice, $corrections, $payable)->totals[$field];
                $documents++;
                $stornos++;
                $partial += count($back) < count(array_filter($left, fn (array $line): bool => $line['returnable'] > 0)) ? 1 : 0;
                array_push($open, ...array_map(fn (int $position): string => $rows[$position - 1][0], array_keys($back)));
            }
        } catch (Rejection) {
            // Oprava, která nic nevrací (položka je po slevě za nulu).
            continue;
        }
        if ($open !== [] && ! $bill($open)) {
            continue;
        }
        $finished++;
        $split += $kind !== 'none' && count(array_unique(array_column($lines, 'vatCode'))) > 1 && array_any($discounts, fn (AppliedDiscount $discount): bool => $discount->splitByRate()) ? 1 : 0;
        $whole = Quotes::revision($company, $quote)->totals[$field];
        if (abs($sum - $whole) > ($kind === 'none' ? 0 : 2 * $documents)) {
            $deviations[] = "{$case} {$kind}: {$sum} místo {$whole} na {$documents} dokladech";
        }
        $left = CompanyContext::run($company->id, fn () => DiscountsLeft::of($quote, $discounts)->left);
        if (array_filter($left, fn (AppliedDiscount $discount): bool => $discount->givenOnce()) !== []) {
            $deviations[] = "{$case} {$kind}: zbyla sleva ".json_encode(array_map(fn (AppliedDiscount $discount): array => $discount->data(), $left));
        }
    }
    fwrite(STDERR, "{$field}: dofakturovaných nabídek {$finished}, storen {$stornos}, z toho částečných {$partial}, odmítnutých částí {$refusals}, se slevou bez DPH ve dvou sazbách {$split}\n");

    expect($deviations)->toBe([])
        ->and([$finished > 25, $stornos > 50, $partial > 15, $split > 10])->toBe([true, true, true, true]);
})->with(['sazby jako v nabídce' => [false], 'sazby položek se na fakturách mění' => [true]]);
