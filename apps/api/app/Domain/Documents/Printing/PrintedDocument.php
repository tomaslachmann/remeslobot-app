<?php

namespace App\Domain\Documents\Printing;

use App\Domain\Documents\Document;
use App\Domain\Documents\Isdoc\IsdocWriter;
use App\Domain\Documents\Payment\IssuedPayment;
use App\Domain\Documents\Totals\SpokenAmount;
use App\Domain\Documents\Types\DocumentTypes;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;
use LogicException;
use stdClass;

/**
 * Data tištěného dokladu pro šablonu PDF (#1449, šablona #1450; ADR 0039, design sekce 19). Čte jen zapečetěné
 * stejně jako {@see IsdocWriter}: snímek stran, den vystavení, plnění a splatnost, součty a částky položek
 * z `DocumentTotals`, platbu z {@see IssuedPayment} a položky z `document_lines`. Nic nepřepočítává a živá data
 * firmy ani zákazníka nečte, takže pozdější změna tisk nezmění. Volá se v kontextu firmy dokladu.
 *
 * Všechno je už text pro člověka (částky, data, sazby), šablona jen skládá. Titul dává typ dokladu
 * ({@see DocumentTypes}); daňový charakter dokladu určuje, zda je dodavatel plátce DPH.
 */
final class PrintedDocument
{
    /** Podtitul dokladu neplátce (design sekce 19). */
    public const string NON_PAYER_SUBTITLE = 'daňový doklad není · neplátce DPH';

    /** Údaj u dodavatele neplátce (design sekce 19). */
    public const string NON_PAYER_SUPPLIER = 'Není plátce DPH';

    /** Poznámka u částky na dokladu neplátce (design sekce 19). */
    public const string NON_PAYER_NOTICE = 'Dodavatel není plátcem DPH.';

    /**
     * @return array{title: string, subtitle: string|null, number: string, supplier: array<string, mixed>, buyer: array<string, mixed>, dates: array{issued: string, taxable: string, due: string}, payment: array{method: string, account: string|null, variable_symbol: string|null, payable: string, label: string}, lines: list<array<string, string|null>>, recap: list<array<string, string|null>>, sums: array<string, string|null>, notices: list<string>, correction: array{reference: string, reason: string}|null}
     *
     * @throws LogicException když doklad není vystavený nebo má poškozený snímek (i bez údaje o plátci DPH)
     */
    public static function of(Document $document): array
    {
        if ($document->state !== Document::ISSUED || $document->issue_date === null || $document->taxable_date === null || $document->totals === null) {
            throw new LogicException('Tisk vzniká jen z vystaveného dokladu.');
        }
        $supplier = $document->supplier_snapshot ?? [];
        $vatPayer = is_bool($supplier['vat_payer'] ?? null) ? $supplier['vat_payer'] : throw new LogicException('Snímek dodavatele nemá údaj o plátci DPH.');
        $payment = IssuedPayment::of($document);
        $type = app(DocumentTypes::class)->get($document->doc_type);
        // Jediné místo pravidla, kdy se tiskne účet a VS: platba na účet a typ dokladu platební údaje tiskne (#1451).
        $toAccount = $payment->method->paysToAccount() && $type->printsPaymentDetails();
        $printed = new PrintedLines($document->totals, $payment->currency, $vatPayer);
        /** @var list<stdClass> $lines */
        $lines = DB::table('document_lines')->where('document_id', $document->id)->orderBy('position')
            ->get(['position', 'name', 'quantity', 'unit', 'unit_price', 'vat_mode'])->all();
        $notices = $document->totals['notices'] ?? [];

        return [
            'title' => $type->printedTitle($vatPayer),
            'subtitle' => $vatPayer ? null : self::NON_PAYER_SUBTITLE,
            'number' => $payment->documentNumber,
            'supplier' => [
                ...PrintedParty::of($supplier),
                'vat_status' => $vatPayer ? null : self::NON_PAYER_SUPPLIER,
                // TODO(#1454): údaj o zápisu v rejstříku (§ 435 OZ), až bude ve snímku dodavatele.
                'registry' => null,
            ],
            'buyer' => PrintedParty::of($document->buyer_snapshot ?? []),
            'dates' => [
                'issued' => self::date($document->issue_date),
                'taxable' => self::date($document->taxable_date),
                'due' => self::date((string) $payment->dueDate),
            ],
            'payment' => [
                'method' => $payment->method->printedName(),
                'account' => $toAccount ? $payment->account?->formatted() : null,
                'variable_symbol' => $toAccount ? $payment->variableSymbol : null,
                'payable' => Typeset::number(SpokenAmount::of($payment->payable, $payment->currency)),
                'label' => $type->printedAmountLabel(),
            ],
            'lines' => $printed->lines($lines),
            'recap' => $printed->recap(),
            'sums' => $printed->sums(),
            'notices' => [...($vatPayer ? [] : [self::NON_PAYER_NOTICE]), ...(is_array($notices) ? array_values(array_filter($notices, is_string(...))) : [])],
            'correction' => self::correction($document),
        ];
    }

    /**
     * Blok opravy u dokladu, který opravuje jiný (§ 45 ZDPH, #1451): „Opravuje fakturu č. 2026000001 ze dne
     * 5. 11. 2026“ a důvod opravy. Řídí ho odkaz na opravovaný doklad, ne typ; jak se opravovaný doklad ve větě
     * jmenuje, říká modul jeho typu. Rozdíl základu a daně jsou součty opravného dokladu.
     *
     * @return array{reference: string, reason: string}|null
     */
    private static function correction(Document $document): ?array
    {
        if ($document->original_document_id === null) {
            return null;
        }
        $original = Document::query()->findOrFail($document->original_document_id);
        if ($original->issue_date === null || $document->correction_reason === null) {
            throw new LogicException('Opravný doklad nemá vystavený opravovaný doklad nebo důvod opravy.');
        }
        $type = app(DocumentTypes::class)->get($original->doc_type);

        return [
            'reference' => sprintf('Opravuje %s č. %s ze dne %s', $type->printedReference(), IssuedPayment::of($original)->documentNumber, self::date($original->issue_date)),
            'reason' => $document->correction_reason,
        ];
    }

    /** Den jako na dokladu v designu: „29. 10. 2026“, nezlomitelně. */
    private static function date(string $date): string
    {
        $day = DateTimeImmutable::createFromFormat('!Y-m-d', $date);

        return $day === false ? throw new LogicException('Vystavený doklad má poškozené datum.') : Typeset::number($day->format('j. n. Y'));
    }
}
