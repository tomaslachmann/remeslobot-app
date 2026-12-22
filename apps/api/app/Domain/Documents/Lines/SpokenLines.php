<?php

namespace App\Domain\Documents\Lines;

use App\Domain\Documents\Document;
use App\Domain\Documents\Totals\SpokenAmount;

/**
 * Položky dokladu, jak je čte model (#292): jediný převod řádků `document_lines` ({@see DocumentLines::of()}) a částek
 * položek ze snímku součtů na fakta k vyslovení. Sdílí ho nástroje Báry (`JobDocuments`, odtud i tvrzení
 * `invoice_lines`) a detail dobropisu v Šuplíku (`CreditNotesRecordKind`); každé místo si z položky jen vybere klíče,
 * které ukazuje, nic nepřevádí znovu. Částky jsou ve tvaru k vyslovení ({@see SpokenAmount}), nic se nepočítá.
 *
 * @phpstan-type SpokenLine array{name: string, quantity: string, unit: string, unit_price: string, total?: string, vat_code: string|null, vat_rate_bp: int}
 */
final class SpokenLines
{
    /**
     * Položky dokladu v pořadí: název, jak je uložený (i s konci řádků z diktátu), množství (desetinný řetězec
     * sloupce), kód jednotky, jednotková cena, cena celé položky (`total` ze snímku součtů, s daní u plátce; chybí,
     * když ji snímek nemá), kód a sazba DPH.
     *
     * @return list<SpokenLine>
     */
    public static function of(Document $document, string $currency): array
    {
        $lines = DocumentLines::of($document);

        return array_map(function (object $line, int $index) use ($document, $currency): array {
            $total = data_get($document->totals, "lines.{$index}.total");

            return [
                'name' => $line->name,
                'quantity' => $line->quantity,
                'unit' => $line->unit,
                'unit_price' => SpokenAmount::of($line->unit_price, $currency),
                ...(is_int($total) ? ['total' => SpokenAmount::of($total, $currency)] : []),
                'vat_code' => $line->vat_code,
                'vat_rate_bp' => $line->vat_rate_bp,
            ];
        }, $lines, array_keys($lines));
    }
}
