<?php

namespace App\Domain\Quotes\Pdf;

use App\Domain\Company\Company;
use App\Domain\Documents\Printing\PrintedDocument;
use App\Domain\Documents\Printing\PrintedLines;
use App\Domain\Documents\Printing\PrintedParty;
use App\Domain\Documents\Printing\Typeset;
use App\Domain\Documents\Snapshot\Parties;
use App\Domain\Jobs\Job;
use App\Domain\People\Person;
use App\Domain\Quotes\Quote;
use App\Domain\Quotes\QuoteRevision;
use App\Support\Text\Blank;
use Carbon\CarbonInterface;
use DateTimeImmutable;
use LogicException;

/**
 * Data tištěné verze nabídky pro šablonu `resources/typst/quote` (#1457, vzor {@see PrintedDocument}). Čte jen
 * snímek odeslané verze: položky z `quote_lines`, součty z `QuoteRevision::$totals` a platnost; nic nepřepočítává,
 * takže tisk drží částky, které zákazník dostal. Položky a součty skládá {@see PrintedLines} jako u dokladu, takže
 * DPH tiskne jen plátce a částky mají stejnou sazbu. Strany jsou dodavatel (údaje firmy z kontextu) a zákazník
 * zakázky; nabídka není daňový doklad, nemá číslo účtu, variabilní symbol ani QR Platbu.
 *
 * Volá se v kontextu firmy nabídky.
 */
final class PrintedQuote
{
    /** Titul nabídky; CONTEXT: Nabídka (ne „cenová nabídka“). */
    public const string TITLE = 'Nabídka';

    /** Popisek částky pod součty. */
    public const string TOTAL_LABEL = 'Cena nabídky';

    /**
     * @return array{title: string, job: string, number: string, vat_payer: bool, supplier: array<string, mixed>, customer: array<string, mixed>|null, dates: array{sent: string, valid_until: string|null}, lines: list<array<string, string|null>>, sums: array<string, string|null>, notices: list<string>, total_label: string}
     *
     * @throws LogicException když verze neodešla nebo má poškozený snímek
     */
    public static function of(QuoteRevision $revision): array
    {
        if ($revision->sent_at === null) {
            throw new LogicException('Tisk vzniká jen z odeslané verze nabídky.');
        }
        $company = Company::current();
        $supplier = Parties::supplier($company, null);
        $vatPayer = $supplier['vat_payer'];
        $job = Job::query()->findOrFail(Quote::query()->findOrFail($revision->quote_id)->job_id);
        $customer = Person::query()->with('identifiers')->find($job->customer_person_id);
        $printed = new PrintedLines($revision->totals, $revision->currency, $vatPayer);
        $registry = $supplier['registry_entry'];

        return [
            'title' => self::TITLE,
            'job' => $job->title,
            'number' => (string) $revision->revision_no,
            'vat_payer' => $vatPayer,
            'supplier' => [
                ...PrintedParty::of($supplier),
                'vat_status' => $vatPayer ? null : PrintedDocument::NON_PAYER_SUPPLIER,
                'registry' => is_string($registry) ? Blank::trimToNull($registry) : null,
            ],
            'customer' => $customer instanceof Person ? PrintedParty::ofPerson($customer) : null,
            'dates' => [
                'sent' => self::date($revision->sent_at->setTimezone($company->timezone->name)->format('Y-m-d')),
                'valid_until' => $revision->valid_until === null ? null : self::date($revision->valid_until),
            ],
            'lines' => $printed->lines(array_map(fn (array $row): object => (object) $row, $revision->lines())),
            'sums' => $printed->sums(),
            'notices' => $vatPayer ? [] : [PrintedDocument::NON_PAYER_NOTICE],
            'total_label' => self::TOTAL_LABEL,
        ];
    }

    /** Čas vzniku PDF je čas odeslání verze, takže tatáž verze dá vždy tytéž bajty. */
    public static function createdAt(QuoteRevision $revision): DateTimeImmutable
    {
        $sentAt = $revision->sent_at;

        return $sentAt instanceof CarbonInterface ? $sentAt->toDateTimeImmutable() : throw new LogicException('Tisk vzniká jen z odeslané verze nabídky.');
    }

    /** Den jako na dokladu: „29. 10. 2026“, nezlomitelně. */
    private static function date(string $date): string
    {
        $day = DateTimeImmutable::createFromFormat('!Y-m-d', $date);

        return $day === false ? throw new LogicException('Verze nabídky má poškozené datum.') : Typeset::number($day->format('j. n. Y'));
    }
}
