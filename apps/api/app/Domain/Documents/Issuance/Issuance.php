<?php

namespace App\Domain\Documents\Issuance;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Rejection;
use App\Domain\Company\Company;
use App\Domain\Documents\Document;
use App\Domain\Documents\Events\DocumentIssued;
use App\Domain\Documents\Internal\NumberSeries;
use App\Domain\Documents\PriceBases\PriceBases;
use App\Domain\Documents\Seal\Seal;
use App\Domain\Documents\Snapshot\Parties;
use App\Domain\Documents\Snapshot\RequiredDetails;
use App\Domain\Documents\Types\DocumentTypes;
use App\Support\Database\TransactionLock;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;

/**
 * Vystavení dokladu (CONTEXT: Vystavení; ADR 0003 a 0039): jediné místo, kde koncept dostane číslo, snapshot
 * a pečeť. Volá ho akce vystavení ve své transakci s konceptem zamčeným pro úpravu; podle typu dokladu se
 * nevětví, takže ho použije i akce jiného typu dokladu.
 *
 * Pořadí je pevné: strany dokladu a jejich povinné údaje ({@see RequiredDetails}), zaokrouhlení částky k úhradě
 * podle typu dokladu (`DocumentType::payableFits()`), položky, číslo z řady typu
 * a roku pod `FOR UPDATE`, zámek řetězu pečetí firmy, pečeť a jediný
 * zápis, kterým se koncept stane vystaveným dokladem. Odmítnutí kdekoli po cestě vrátí celou transakci i s posunem
 * řady, takže číslo nepropadne. Po tom zápisu už databáze žádnou změnu dokladu ani položek nedovolí.
 *
 * Rok řady i den vystavení (`issue_date`) jsou z okamžiku vystavení v časovém pásmu firmy, ne v UTC. Den
 * vystavení jde do snímku a pečeti, takže pozdější změna pásma firmy doklad nezmění. Okamžik bere volající
 * jednou, na celé sekundy (tolik drží sloupec `issued_at` a tolik jde do pečeti), a odvozuje z něj i den
 * plnění obsahu. Splatnost je den vystavení plus lhůta z platebních podmínek obsahu a zapečetí se se způsobem
 * platby ({@see PaymentTerms}).
 */
final class Issuance
{
    /**
     * @param  CarbonImmutable  $issuedAt  okamžik vystavení na celé sekundy
     * @return array{document_id: string, version: int, year: int, number: int, seal_hash: string}
     *
     * @throws Rejection `document_already_issued`, `invalid_price_basis`, povinné údaje stran z {@see RequiredDetails},
     *                   `number_series_exhausted`
     * @throws LogicException když částka k úhradě neodpovídá zaokrouhlení typu dokladu
     */
    public static function issue(ActionContext $context, Document $document, DocumentContent $content, CarbonImmutable $issuedAt): array
    {
        if ($document->state !== Document::DRAFT) {
            throw new Rejection('document_already_issued', 'Doklad už je vystavený.');
        }
        if (PriceBases::registered()->find($content->priceBasis) === null) {
            throw new Rejection('invalid_price_basis', 'Neznámý základ ceny dokladu.');
        }
        // Zlomek sekundy by sloupec `issued_at` neudržel a pečeť by se počítala z jiného okamžiku, než vrátí databáze.
        if ($issuedAt->micro !== 0) {
            throw new LogicException('Okamžik vystavení musí být na celé sekundy.');
        }
        $company = Company::current();
        $issueDate = $company->timezone->localDate($issuedAt);
        $year = $issueDate->year;
        $supplier = Parties::supplier($company, $content->payment->bankAccount);
        $buyer = Parties::buyer($document->job_id);
        RequiredDetails::check($supplier, $buyer, $content->lines);
        $type = app(DocumentTypes::class)->get($document->doc_type);
        if (! $type->payableFits($content->totals->total, $content->totals->payable, $content->payment->method)) {
            throw new LogicException('Částka k úhradě neodpovídá zaokrouhlení typu dokladu.');
        }
        self::writeLines($document, $content);

        $taken = NumberSeries::take($type, $year);
        TransactionLock::acquire(Seal::LOCK, $document->company_id);
        [$lastNo, $lastHash] = Seal::last();
        $snapshot = [
            'taxable_date' => (string) $content->taxableDate,
            'issue_date' => (string) $issueDate,
            'due_date' => (string) $content->payment->dueDate($issueDate),
            'payment_method' => $content->payment->method->value,
            'price_basis' => $content->priceBasis,
            'correction_reason' => $content->correctionReason,
            'supplier_snapshot' => $supplier,
            'buyer_snapshot' => $buyer,
            'totals' => $content->totals->toArray(),
            'seal_no' => $lastNo + 1,
        ];
        $sealHash = Seal::hash([
            'id' => $document->id,
            'doc_type' => $document->doc_type,
            'year' => $year,
            'number' => $taken['number'],
            'issued_at' => $issuedAt,
            'original_document_id' => $document->original_document_id,
            ...$snapshot,
        ], $lastHash);

        // Verze se posouvá tímtéž zápisem: po něm už je doklad neměnný.
        $document->forceFill([
            ...$snapshot,
            'state' => Document::ISSUED,
            'series_id' => $taken['series_id'],
            'number' => $taken['number'],
            'issued_at' => $issuedAt,
            'seal_hash' => $sealHash,
            'prev_seal_hash' => $lastHash,
            'version' => $document->version + 1,
        ])->save();

        return [
            ...$document->recorded($context, DocumentIssued::class, ['year' => $year, 'number' => $taken['number']]),
            'year' => $year,
            'number' => $taken['number'],
            'seal_hash' => $sealHash,
        ];
    }

    /** Položky v pořadí obsahu; koncept žádné jiné nemá. */
    private static function writeLines(Document $document, DocumentContent $content): void
    {
        DB::table('document_lines')->where('document_id', $document->id)->delete();
        DB::table('document_lines')->insert(array_map(fn (array $line, int $index) => [
            ...$line,
            'id' => (string) Str::uuid7(),
            'company_id' => $document->company_id,
            'document_id' => $document->id,
            'position' => $index + 1,
            'currency' => 'CZK',
        ], $content->lines, array_keys($content->lines)));
    }
}
