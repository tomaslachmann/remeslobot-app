<?php

namespace App\Domain\Documents\Isdoc;

use App\Domain\Documents\PriceBases\PriceBasis;
use App\Domain\Documents\VatModes\VatModes;
use App\Domain\Units\Unit;
use LogicException;
use stdClass;
use XMLWriter;

/**
 * Peníze ISDOC ze snímku součtů dokladu (`documents.totals`, tvar `ComputedTotals::toArray()`): položky,
 * rekapitulace DPH (`TaxTotal`) a celkové částky (`LegalMonetaryTotal`). Každá částka je převzatá ze snímku,
 * jen se zapíše v korunách; nic se nepřepočítává. Doklad zatím nezná zálohy ani dříve uplatněné částky, proto
 * jsou `AlreadyClaimed*` a `PaidDepositsAmount` nula a `Difference*` se rovná částce (TODO(#502): zálohy).
 */
final readonly class IsdocAmounts
{
    /**
     * @param  array<string, mixed>  $totals  snímek součtů vystaveného dokladu
     * @param  PriceBasis  $basis  základ ceny dokladu: určuje, zda se DPH počítala zdola, nebo shora
     */
    public function __construct(private array $totals, private PriceBasis $basis) {}

    /** @param  list<stdClass>  $lines  řádky `document_lines` v pořadí `position` */
    public function lines(XMLWriter $xml, array $lines): void
    {
        $computed = $this->list('lines');
        if (count($computed) !== count($lines)) {
            throw new LogicException('Snímek součtů nemá částky ke všem položkám dokladu.');
        }
        $modes = VatModes::registered();
        $xml->startElement('InvoiceLines');
        foreach ($lines as $index => $line) {
            $amounts = $computed[$index];
            $code = $modes->get(self::text($line->vat_mode))->reverseChargeCode();
            $xml->startElement('InvoiceLine');
            $xml->writeElement('ID', self::text($line->position));
            $xml->startElement('InvoicedQuantity');
            $xml->writeAttribute('unitCode', Unit::from(self::text($line->unit))->documentCode());
            $xml->text(self::text($line->quantity));
            $xml->endElement();
            $xml->writeElement('LineExtensionAmount', self::money($amounts['base']));
            $xml->writeElement('LineExtensionAmountTaxInclusive', self::money($amounts['total']));
            $xml->writeElement('LineExtensionTaxAmount', self::money($amounts['vat']));
            $xml->writeElement('UnitPrice', self::money($amounts['unit_price_net']));
            $xml->writeElement('UnitPriceTaxInclusive', self::money($amounts['unit_price_gross']));
            $xml->startElement('ClassifiedTaxCategory');
            $xml->writeElement('Percent', self::percent($amounts['vat_rate_bp']));
            $xml->writeElement('VATCalculationMethod', $this->basis->excludesVat() ? '0' : '1');
            if ($code !== null) {
                $xml->startElement('LocalReverseCharge');
                $xml->writeElement('LocalReverseChargeCode', $code);
                $xml->endElement();
            }
            $xml->endElement();
            $xml->startElement('Item');
            $xml->writeElement('Description', self::text($line->name));
            $xml->endElement();
            $xml->endElement();
        }
        $xml->endElement();
    }

    /** Rekapitulace DPH: jeden `TaxSubTotal` na řádek rekapitulace, v jejím pořadí. */
    public function taxTotal(XMLWriter $xml): void
    {
        $modes = VatModes::registered();
        $xml->startElement('TaxTotal');
        foreach ($this->list('recap') as $row) {
            $xml->startElement('TaxSubTotal');
            foreach (['Taxable' => 'base', 'Tax' => 'vat', 'TaxInclusive' => 'total'] as $name => $key) {
                $xml->writeElement("{$name}Amount", self::money($row[$key]));
            }
            foreach (['Taxable', 'Tax', 'TaxInclusive'] as $name) {
                $xml->writeElement("AlreadyClaimed{$name}Amount", self::money(0));
            }
            foreach (['Taxable' => 'base', 'Tax' => 'vat', 'TaxInclusive' => 'total'] as $name => $key) {
                $xml->writeElement("Difference{$name}Amount", self::money($row[$key]));
            }
            $xml->startElement('TaxCategory');
            $xml->writeElement('Percent', self::percent($row['vat_rate_bp']));
            $xml->writeElement('LocalReverseChargeFlag', $modes->get(self::text($row['vat_mode']))->reverseChargeCode() !== null ? 'true' : 'false');
            $xml->endElement();
            $xml->endElement();
        }
        $xml->writeElement('TaxAmount', self::money($this->totals['vat'] ?? null));
        $xml->endElement();
    }

    /** Celkové částky dokladu; zaokrouhlení hotovosti je samostatný řádek, k úhradě je `payable`. */
    public function monetaryTotal(XMLWriter $xml): void
    {
        $xml->startElement('LegalMonetaryTotal');
        $xml->writeElement('TaxExclusiveAmount', self::money($this->totals['base'] ?? null));
        $xml->writeElement('TaxInclusiveAmount', self::money($this->totals['total'] ?? null));
        $xml->writeElement('AlreadyClaimedTaxExclusiveAmount', self::money(0));
        $xml->writeElement('AlreadyClaimedTaxInclusiveAmount', self::money(0));
        $xml->writeElement('DifferenceTaxExclusiveAmount', self::money($this->totals['base'] ?? null));
        $xml->writeElement('DifferenceTaxInclusiveAmount', self::money($this->totals['total'] ?? null));
        $xml->writeElement('PayableRoundingAmount', self::money($this->totals['cash_rounding'] ?? null));
        $xml->writeElement('PaidDepositsAmount', self::money(0));
        $xml->writeElement('PayableAmount', self::money($this->totals['payable'] ?? null));
        $xml->endElement();
    }

    /** @return list<array<string, mixed>> */
    private function list(string $key): array
    {
        $rows = $this->totals[$key] ?? null;
        if (! is_array($rows)) {
            throw new LogicException("Snímek součtů nemá {$key}.");
        }
        $list = [];
        foreach ($rows as $row) {
            if (! is_array($row)) {
                throw new LogicException("Řádek {$key} ve snímku součtů není objekt.");
            }
            /** @var array<string, mixed> $row tvar `ComputedTotals::toArray()` */
            $list[] = $row;
        }

        return $list;
    }

    /** Haléře jako koruny se dvěma desetinnými místy, přesně (bez desetinného čísla). */
    private static function money(mixed $halere): string
    {
        if (! is_int($halere)) {
            throw new LogicException('Částka ve snímku součtů není celé číslo haléřů.');
        }

        return bcdiv((string) $halere, '100', 2);
    }

    /** Sazba v basis pointech jako procenta (2100 → 21.00). */
    private static function percent(mixed $basisPoints): string
    {
        return bcdiv(self::text($basisPoints) === '' ? '0' : self::text($basisPoints), '100', 2);
    }

    private static function text(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }
}
