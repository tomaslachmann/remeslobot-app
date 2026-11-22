<?php

namespace App\Domain\Documents\Isdoc;

use App\Domain\Company\Company;
use App\Domain\Documents\Document;
use App\Domain\Documents\PriceBases\PriceBases;
use App\Domain\Documents\Types\DocumentTypes;
use Illuminate\Support\Facades\DB;
use Locale;
use LogicException;
use stdClass;
use XMLWriter;

/**
 * ISDOC 6.0.2 vystaveného dokladu (ADR 0039, #270). Píše jen snímek vystavení: strany, součty a částky položek
 * z `DocumentTotals`, položky z `document_lines`. Nic nepřepočítává a živá data firmy ani zákazníka nečte, takže
 * opakovaný zápis dá týž dokument. UUID je `documents.id` velkými písmeny: vzniká s konceptem a databáze ho po
 * vystavení nedovolí změnit.
 *
 * Volá se v kontextu firmy dokladu. Okamžik vystavení se převádí na den v časovém pásmu firmy, stejně jako
 * rok číselné řady při vystavení.
 *
 * TODO(#271): `PaymentMeans` (účet, splatnost, VS) chybí; snímek je nenese a rozhodnutí o nich čeká.
 * TODO(#54): dobropis potřebuje odkaz na opravovaný doklad (`OriginalDocumentReferences`).
 */
final class IsdocWriter
{
    public const string NAMESPACE = 'http://isdoc.cz/namespace/2013';

    public const string VERSION = '6.0.2';

    public static function write(Document $document): string
    {
        if ($document->state !== Document::ISSUED || $document->issued_at === null || $document->totals === null) {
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

        self::header($xml, $document, self::text($lines[0]->currency ?? null));
        self::party($xml, 'AccountingSupplierParty', self::supplier($document->supplier_snapshot ?? []));
        self::party($xml, 'AccountingCustomerParty', self::buyer($document->buyer_snapshot ?? []));

        $amounts = new IsdocAmounts($document->totals ?? [], PriceBases::registered()->get((string) $document->price_basis));
        $amounts->lines($xml, $lines);
        $amounts->taxTotal($xml);
        $amounts->monetaryTotal($xml);

        $xml->endElement();
        $xml->endDocument();

        return $xml->outputMemory();
    }

    private static function header(XMLWriter $xml, Document $document, string $currency): void
    {
        $issuedAt = $document->issued_at ?? throw new LogicException('Vystavený doklad má okamžik vystavení.');
        $year = DB::table('number_series')->where('id', $document->series_id)->value('year');
        $supplier = $document->supplier_snapshot ?? [];
        $notices = $document->totals['notices'] ?? [];

        $type = app(DocumentTypes::class)->get($document->doc_type);
        $xml->writeElement('DocumentType', (string) $type->isdocCode());
        $xml->writeElement('ID', $type->documentNumber((int) self::text($year), (int) $document->number));
        $xml->writeElement('UUID', strtoupper($document->id));
        $xml->writeElement('IssueDate', (string) Company::current()->timezone->localDate($issuedAt));
        $xml->writeElement('TaxPointDate', (string) $document->taxable_date);
        $xml->writeElement('VATApplicable', ($supplier['vat_payer'] ?? false) === true ? 'true' : 'false');
        $xml->writeElement('ElectronicPossibilityAgreementReference', '');
        if (is_array($notices) && $notices !== []) {
            $xml->writeElement('Note', implode(' ', array_map(self::text(...), $notices)));
        }
        $xml->writeElement('LocalCurrencyCode', $currency);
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
        $texts = array_map(self::text(...), $address);

        return [
            'id' => self::text($snapshot['ico'] ?? null),
            'name' => self::text($snapshot['name'] ?? null),
            'address' => $texts,
            'dic' => self::text($snapshot['dic'] ?? null),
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
        return ['id' => '', 'name' => self::text($snapshot['name'] ?? null), 'address' => [], 'dic' => ''];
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

    private static function text(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }
}
