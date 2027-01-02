<?php

namespace App\Domain\Assistant\Tools\ProposeCreditNote;

use App\Domain\Actions\Rejection;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Documents\CreditNotes\CreditNoteContent;
use App\Domain\Documents\CreditNotes\InvoiceCredits;
use App\Domain\Documents\Document;
use App\Domain\Documents\Payment\IssuedPayment;
use App\Domain\Documents\PriceBases\PriceBases;
use App\Domain\Documents\Totals\SpokenAmount;
use App\Domain\Quotes\Content\QuoteLine;
use App\Domain\Units\Quantity\Quantity;
use App\Domain\Units\Unit;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Položky faktury pro model nástroje `propose_credit_note` (#54, B2): číslo, název, množství a cena za jednotku
 * v základu cen faktury a u položek, které už opravily dobropisy, co z nich zbývá ({@see CreditNoteContent::remaining()}).
 * Model z výpisu pozná, kterou položku a o kolik řemeslník opravuje; kód jeho větu nevykládá (ADR 0041). Výpis řekne
 * i opravy karty, která na fakturu čeká, protože nová karta ji nahradí (review #1441 S3). Volá se ve firmě tahu.
 *
 * @phpstan-import-type Correction from CreditNoteContent
 */
final class InvoiceLines
{
    /** TODO(#746): změna textu pro model bez evalu. */
    public const string LISTING = 'Položky faktury %s%s: %s.%s%s Pošli propose_credit_note znovu s corrections podle toho, co řekl řemeslník, '
        .'všechny opravy, které mají platit, v jednom volání: line je číslo položky, quantity o kolik jednotek méně (text, třeba "1"), '
        .'nebo amount, kolik peněz za položku dostane zpět, jako číslo, jak ho řekl (500 Kč → 500); je to částka s DPH, i když jsou ceny položek bez DPH, jen když řekl bez DPH, pošli k ní amount_vat without_vat.';

    /** Faktura se slevou (#2563): slevu vrací poměrně kód ({@see CreditNoteContent}). TODO(#746): změna textu pro model bez evalu. */
    public const string DISCOUNT_ROWS = ' Faktura má řádky slevy (záporná cena). Do oprav je neposílej: quantity vrátí cenu po slevě, nástroj slevu poměrně '
        .'dopočítá; amount vrátí přesně tu částku, kterou pošleš, nejvýš cenu položky po slevě. Celou fakturu vrátíš tak, že pošleš všechny ostatní položky celé.';

    /** Za zbytkem položky, za kterou se vrací jiná částka, než je její cena (sleva, DPH). TODO(#746): změna textu pro model bez evalu. */
    public const string RETURNABLE = ' (amount za všechno, co zbývá: %s)';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string CREDITED = ' K faktuře už jsou vystavené dobropisy na %s, u položek je, co po nich zbývá. Než navrhneš další, řekni to řemeslníkovi, ať neopravuje totéž dvakrát.';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string WAITING = ' Na kartě čeká dobropis s opravami: %s. Nová karta ho nahradí, takže pošli i tyhle opravy, pokud mají platit.';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string EXHAUSTED = CreditNoteTarget::NOT_PROPOSED.'faktura %s je celá opravená dobropisy (%s), další dobropis k ní nejde. Řekni to řemeslníkovi.';

    /**
     * Výpis položek faktury; u faktury celé opravené dobropisy rada, že další nejde.
     *
     * @param  list<list<Correction>>  $waiting  opravy karet dobropisu, které na fakturu čekají
     */
    public static function listing(Document $invoice, array $waiting): ToolOutcome
    {
        $state = self::state($invoice);
        if ($state instanceof ToolOutcome) {
            return $state;
        }
        [$remaining, $credited] = $state;
        $touched = array_column(InvoiceCredits::lines($invoice), 'corrected_line_id', 'corrected_line_id');
        $lines = self::lines($invoice)->map(function (object $line) use ($remaining, $touched): string {
            $listed = sprintf('%d. %s, %s × %s', $line->position, $line->name, self::quantity((string) $line->quantity, (string) $line->unit), SpokenAmount::of((int) $line->unit_price));
            $left = $remaining[(int) $line->position];

            return match (true) {
                ! isset($touched[$line->id]) => $listed,
                $left['amount'] === 0 => "{$listed}, celá opravená dobropisy",
                default => sprintf('%s, po dobropisech zbývá %s za %s', $listed, self::quantity($left['quantity'], (string) $line->unit), SpokenAmount::of($left['amount']))
                    // Kolik peněz za položku ještě jde vrátit, když je na ní sleva nebo daň: „vrať mu všechno za obklad“ po dřívější vrácené částce.
                    .($line->origin === QuoteLine::DISCOUNT || $left['returnable'] === $left['amount'] ? '' : sprintf(self::RETURNABLE, SpokenAmount::of($left['returnable']))),
            };
        })->all();

        return new ToolOutcome(sprintf(
            self::LISTING,
            IssuedPayment::of($invoice)->documentNumber,
            self::basis($invoice),
            implode('; ', $lines),
            $credited === 0 ? '' : sprintf(self::CREDITED, SpokenAmount::of($credited)),
            $waiting === [] ? '' : sprintf(self::WAITING, implode('; ', array_map(fn (array $corrections) => self::spoken($invoice, $corrections), $waiting))),
        ).self::discountRows($invoice));
    }

    /** Rada, jak opravovat fakturu se slevou; u faktury bez slevy nic. */
    public static function discountRows(Document $invoice): string
    {
        return self::lines($invoice)->contains('origin', QuoteLine::DISCOUNT) ? self::DISCOUNT_ROWS : '';
    }

    /** Rada, že k faktuře celé opravené dobropisy další nejde; jinak `null`. */
    public static function exhausted(Document $invoice): ?ToolOutcome
    {
        $state = self::state($invoice);

        return $state instanceof ToolOutcome ? $state : null;
    }

    /**
     * Co zbývá z položek faktury ({@see CreditNoteContent::remaining()}) a součet dřívějších dobropisů; u faktury celé
     * opravené dobropisy rada, že další nejde.
     *
     * @return array{array<int, array{quantity: numeric-string, amount: int, returnable: int}>, int}|ToolOutcome
     */
    private static function state(Document $invoice): array|ToolOutcome
    {
        try {
            $remaining = CreditNoteContent::remaining($invoice);
            $credited = InvoiceCredits::credited([$invoice->id])[$invoice->id] ?? 0;
        } catch (Rejection $rejection) {
            return ToolOutcome::error(CreditNoteTarget::NOT_PROPOSED.$rejection->getMessage());
        }
        if (array_filter($remaining, fn (array $line): bool => $line['amount'] > 0) !== []) {
            return [$remaining, $credited];
        }

        return ToolOutcome::error(sprintf(self::EXHAUSTED, IssuedPayment::of($invoice)->documentNumber, SpokenAmount::of($credited)));
    }

    /**
     * Opravy jako věta pro model: „položka 2 o 1 h, položka 1 vrátit 500 Kč“.
     *
     * @param  list<Correction>  $corrections
     */
    public static function spoken(Document $invoice, array $corrections): string
    {
        $units = self::lines($invoice)->mapWithKeys(fn (object $line): array => [(int) $line->position => (string) $line->unit])->all();

        return implode(', ', array_map(fn (array $correction): string => $correction['quantity'] !== null
            ? sprintf('položka %d o %s', $correction['line'], self::quantity($correction['quantity'], $units[$correction['line']] ?? ''))
            : sprintf('položka %d vrátit %s%s', $correction['line'], SpokenAmount::of((int) $correction['amount']), ($correction['amount_vat'] ?? null) === null ? '' : ' bez DPH'), $corrections));
    }

    /** Základ cen položek pro plátce („ (ceny bez DPH)“, „ (ceny s DPH)“); neplátce DPH nemá, nic. */
    private static function basis(Document $invoice): string
    {
        if (($invoice->supplier_snapshot['vat_payer'] ?? false) !== true || $invoice->price_basis === null) {
            return '';
        }

        return PriceBases::registered()->get($invoice->price_basis)->excludesVat() ? ' (ceny bez DPH)' : ' (ceny s DPH)';
    }

    /** @return Collection<int, object{id: string, position: int, name: string, quantity: string, unit: string, unit_price: int, origin: string}> */
    private static function lines(Document $invoice): Collection
    {
        /** @var Collection<int, object{id: string, position: int, name: string, quantity: string, unit: string, unit_price: int, origin: string}> */
        return DB::table('document_lines')->where('document_id', $invoice->id)->orderBy('position')->get(['id', 'position', 'name', 'quantity', 'unit', 'unit_price', 'origin']);
    }

    /** Množství s jednotkou položky („7 h“); neznámá jednotka zůstane bez značky. */
    private static function quantity(string $quantity, string $unit): string
    {
        $label = Unit::tryFrom($unit)?->label();

        return (new Quantity((float) $quantity))->decimal().($label === null ? '' : " {$label}");
    }
}
