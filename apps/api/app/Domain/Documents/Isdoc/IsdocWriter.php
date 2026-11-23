<?php

namespace App\Domain\Documents\Isdoc;

use App\Domain\Documents\Document;
use App\Domain\Documents\Payment\IssuedPayment;
use App\Domain\Documents\PriceBases\PriceBases;
use App\Domain\Documents\Types\DocumentTypes;
use Illuminate\Support\Facades\DB;
use Locale;
use LogicException;
use stdClass;
use XMLWriter;

/**
 * ISDOC 6.0.2 vystaveného dokladu (ADR 0039, #270). Čte jen zapečetěné: snímek vystavení (strany, den
 * vystavení a plnění, součty a částky položek z `DocumentTotals`, platba ze splatnosti, způsobu platby a účtu
 * dodavatele), položky z `document_lines` a rok neměnné číselné řady dokladu. Nic nepřepočítává a živá data firmy ani zákazníka nečte. UUID je `documents.id` velkými
 * písmeny: vzniká s konceptem a databáze ho po vystavení nedovolí změnit.
 *
 * Jediné, co nepochází z dokladu, je český název státu podle kódu ISO 3166 z dat ICU v PHP (`intl`). Opakovaný
 * zápis tak dá týž dokument, dokud se nezmění ICU; na peníze ani identitu dokladu to vliv nemá.
 *
 * Volá se v kontextu firmy dokladu. Texty ze snímku jdou přes {@see IsdocText}.
 *
 * Platbu (`PaymentMeans`) a číslo dokladu bere z {@see IssuedPayment} stejně jako QR platba, takže se nerozejdou.
 * Dobropis odkazuje na opravovanou fakturu ({@see IsdocOriginalReference}) a jeho důvod opravy je v `Note`.
 */
final class IsdocWriter
{
    public const string NAMESPACE = 'http://isdoc.cz/namespace/2013';

    public const string VERSION = '6.0.2';

    public static function write(Document $document): string
    {
        if ($document->state !== Document::ISSUED || $document->issue_date === null || $document->totals === null) {
            throw new LogicException('ISDOC vzniká jen z vystaveného dokladu.');
        }
        $lines = DB::table('document_lines')->where('document_id', $document->id)->orderBy('position')
            ->get(['position', 'name', 'quantity', 'unit', 'vat_mode', 'currency'])->all();
        /** @var list<stdClass> $lines */
        $xml = new XMLWriter;
        $xml->openMemory();
        $xml->setIndent(true);
        $xml->setIndentString('  ');
        $xml->startDocument('1.0', 'UTF-8');
        $xml->startElementNs(null, 'Invoice', self::NAMESPACE);
        $xml->writeAttribute('version', self::VERSION);
        $payment = IssuedPayment::of($document);

        self::header($xml, $document, $payment);
        self::party($xml, 'AccountingSupplierParty', self::supplier($document->supplier_snapshot ?? []));
        self::party($xml, 'AccountingCustomerParty', self::buyer($document->buyer_snapshot ?? []));
        IsdocOriginalReference::write($xml, $document);

        $amounts = new IsdocAmounts($document->totals ?? [], PriceBases::registered()->get((string) $document->price_basis));
        $amounts->lines($xml, $lines);
        $amounts->taxTotal($xml);
        $amounts->monetaryTotal($xml);
        IsdocPaymentMeans::write($xml, $payment);

        $xml->endElement();
        $xml->endDocument();

        return $xml->outputMemory();
    }

    private static function header(XMLWriter $xml, Document $document, IssuedPayment $payment): void
    {
        $supplier = $document->supplier_snapshot ?? [];
        $notices = $document->totals['notices'] ?? [];

        $xml->writeElement('DocumentType', (string) app(DocumentTypes::class)->get($document->doc_type)->isdocCode());
        $xml->writeElement('ID', $payment->documentNumber);
        $xml->writeElement('UUID', strtoupper($document->id));
        $xml->writeElement('IssueDate', (string) $document->issue_date);
        $xml->writeElement('TaxPointDate', (string) $document->taxable_date);
        $xml->writeElement('VATApplicable', ($supplier['vat_payer'] ?? false) === true ? 'true' : 'false');
        $xml->writeElement('ElectronicPossibilityAgreementReference', '');
        // Hlavička má jednu `Note` (XSD): důvod opravy opravného dokladu (§ 45 ZDPH) a za ním poznámky režimů DPH.
        $note = [
            ...($document->correction_reason === null ? [] : ['Důvod opravy: '.IsdocText::of($document->correction_reason)]),
            ...array_map(IsdocText::of(...), is_array($notices) ? array_values($notices) : []),
        ];
        if ($note !== []) {
            $xml->writeElement('Note', implode(' ', $note));
        }
        $xml->writeElement('LocalCurrencyCode', $payment->currency);
        $xml->writeElement('CurrRate', '1');
        $xml->writeElement('RefCurrRate', '1');
    }

    /**
     * Dodavatel ze snímku vystavení.
     *
     * @param  array<string, mixed>  $snapshot
     * @return array{id: string, name: string, address: array<string, string>, dic: string}
     */
    private static function supplier(array $snapshot): array
    {
        /** @var array<string, mixed> $address */
        $address = is_array($snapshot['address'] ?? null) ? $snapshot['address'] : [];
        /** @var array<string, string> $texts */
        $texts = array_map(IsdocText::of(...), $address);

        return [
            'id' => IsdocText::of($snapshot['ico'] ?? null),
            'name' => IsdocText::of($snapshot['name'] ?? null),
            'address' => $texts,
            'dic' => IsdocText::of($snapshot['dic'] ?? null),
        ];
    }

    /**
     * Odběratel ze snímku vystavení. TODO(#48): snímek zatím nese jen jméno; IČO, DIČ a adresu odběratele
     * určí návrh faktury z diktátu, do té doby jsou povinné prvky ISDOC prázdné.
     *
     * @param  array<string, mixed>  $snapshot
     * @return array{id: string, name: string, address: array<string, string>, dic: string}
     */
    private static function buyer(array $snapshot): array
    {
        return ['id' => '', 'name' => IsdocText::of($snapshot['name'] ?? null), 'address' => [], 'dic' => ''];
    }

    /** @param  array{id: string, name: string, address: array<string, string>, dic: string}  $party */
    private static function party(XMLWriter $xml, string $element, array $party): void
    {
        $country = $party['address']['country'] ?? '';
        $xml->startElement($element);
        $xml->startElement('Party');
        $xml->startElement('PartyIdentification');
        $xml->writeElement('ID', $party['id']);
        $xml->endElement();
        $xml->startElement('PartyName');
        $xml->writeElement('Name', $party['name']);
        $xml->endElement();
        $xml->startElement('PostalAddress');
        $xml->writeElement('StreetName', $party['address']['street'] ?? '');
        $xml->writeElement('BuildingNumber', $party['address']['building_number'] ?? '');
        $xml->writeElement('CityName', $party['address']['city'] ?? '');
        $xml->writeElement('PostalZone', $party['address']['postal_code'] ?? '');
        $xml->startElement('Country');
        $xml->writeElement('IdentificationCode', $country);
        // Název státu z kódu ISO 3166 (strukturovaný identifikátor), česky jako doklad.
        $xml->writeElement('Name', $country === '' ? '' : (string) Locale::getDisplayRegion('und-'.$country, 'cs'));
        $xml->endElement();
        $xml->endElement();
        if ($party['dic'] !== '') {
            $xml->startElement('PartyTaxScheme');
            $xml->writeElement('CompanyID', $party['dic']);
            $xml->writeElement('TaxScheme', 'VAT');
            $xml->endElement();
        }
        $xml->endElement();
        $xml->endElement();
    }
}
