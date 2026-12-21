<?php

namespace App\Domain\Assistant\Tools\ProposeInvoice;

use App\Domain\Costs\Cost;
use App\Domain\Costs\Receipts\Lines\ReceiptLines;
use App\Domain\Costs\Receipts\Lines\ReceiptLinesVat;
use App\Domain\Dictation\Preview\CompanyPrices;
use App\Domain\Documents\Drafts\DraftLine;
use App\Domain\Documents\Totals\SpokenAmount;

/**
 * Položka z účtenky za nákupní cenu, ke které faktura ještě přičte DPH (živá zkouška 33, #1465: „dej to za nákupku“,
 * `purchase_vat` „nejde poznat“, Bára se zeptala jen na sazbu a 290 Kč z účtenky šlo na fakturu jako základ s DPH navíc).
 * Fakt ve čtení nákladu nestačil: co z nejistoty plyne, platí až ve chvíli, kdy cena na faktuře je. Kód nic nevykládá,
 * jen porovná čísla: cena za jednotku položky je táž jako nákupní cena její položky účtenky (v korunách), faktura ji bere
 * jako cenu bez DPH (plátce, ceny bez DPH, položka se sazbou) a účtenka neříká, že nákupní ceny jsou bez DPH
 * ({@see ReceiptLinesVat}). Pak Bára dostane, že se DPH přičte, a zeptá se; cenu kód nemění. Volá se ve firmě tahu.
 */
final class PurchasePricedLines
{
    /** TODO(#746): změna textu pro model bez evalu. */
    public const string SAID = ' Položka „%s“ je za nákupní cenu z účtenky %s (nákupní ceny účtenky: %s). Na faktuře je to cena bez DPH a DPH se k ní ještě přičte. '
        .'Jestli to tak řemeslník výslovně nechtěl, řekni mu to a zeptej se ho, jestli má být %s s DPH, nebo bez DPH. '
        .'Když s DPH, pošli propose_invoice znovu s invoice_id, version a u té položky s unit_price_with_vat true; cenu bez DPH spočítá nástroj.';

    /** Měna faktury; nákupní cena v jiné měně se s cenou faktury neporovnává. */
    private const string CURRENCY = 'CZK';

    /** @param list<DraftLine> $lines zapsaný úplný seznam (se zdroji převzatými serverem) */
    public static function sentence(array $lines): string
    {
        $prices = CompanyPrices::current([]);
        if (! $prices->addsVat()) {
            return '';
        }
        $said = '';
        foreach ($lines as $line) {
            $said .= $line->vatCode === null || $line->sourceReceiptLineId === null ? '' : self::line($line);
        }

        return $said;
    }

    private static function line(DraftLine $line): string
    {
        $cost = Cost::query()->find($line->sourceCostId);
        if ($cost === null || $cost->file_id === null || strtoupper((string) $cost->currency) !== self::CURRENCY) {
            return '';
        }
        $stored = ReceiptLines::stored($cost->id, $cost->file_id);
        $purchase = array_values(array_filter($stored, fn (array $item) => strtolower($item['id']) === strtolower((string) $line->sourceReceiptLineId)))[0] ?? null;
        $vat = ReceiptLinesVat::of($cost, $stored);
        if ($purchase === null || $purchase['unit_price'] !== $line->unitPrice || $vat === ReceiptLinesVat::WITHOUT_VAT) {
            return '';
        }
        $price = SpokenAmount::of($line->unitPrice);

        return sprintf(self::SAID, $line->name, $cost->supplier ?? $cost->description ?? '', $vat, $price);
    }
}
