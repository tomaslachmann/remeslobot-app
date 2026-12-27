<?php

namespace App\Domain\Exports\Kinds\AccountantPack;

use App\Domain\Actions\Actor;
use App\Domain\Company\Company;
use App\Domain\Documents\Billing\BillingState;
use App\Domain\Documents\Billing\DocumentBilling;
use App\Domain\Documents\Document;
use App\Domain\Documents\Files\Subject\DocumentSubject;
use App\Domain\Exports\Archive\ExportArchive;
use App\Domain\Exports\Parts\Documents\DocumentsPart;
use App\Domain\Exports\Parts\ExportPart;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\LocalDate;
use Illuminate\Database\Eloquent\Builder;
use LogicException;

/**
 * Vystavené doklady balíku (faktury i dobropisy) podle data plnění: PDF a ISDOC stejně jako v exportu všech dat
 * ({@see DocumentsPart}) a tabulka se zapečetěnými součty, nic se nepřepočítává. „Celkem“ je částka dokladu,
 * „K úhradě“ kolik se skutečně platí: u hotovosti po zaokrouhlení, jinak totéž.
 *
 * Doplněk ({@see PackItems}) má vlastní složku a v tabulce měsíc, za který je. V tabulce je každý doklad balíku, i ten,
 * kterému něco chybí.
 */
final readonly class PackDocumentsPart implements ExportPart
{
    public const string TABLE = 'vydane-doklady.csv';

    /** Den, podle kterého doklad patří do měsíce. */
    private const string DAY = 'documents.taxable_date';

    private const string FOLDER = 'doklady';

    private const string SUPPLEMENT_FOLDER = 'doplnek';

    private const array HEADER = ['Číslo', 'DUZP', 'Odběratel', 'Základ', 'DPH', 'Celkem', 'K úhradě', 'Stav úhrady', 'Doplněk za měsíc', 'Poznámka'];

    /** @var array<value-of<BillingState>, string> dobropis vlastní úhradu nemá */
    private const array STATES = [
        BillingState::None->value => '',
        BillingState::Payable->value => 'k úhradě',
        BillingState::Overdue->value => 'po splatnosti',
        BillingState::Paid->value => 'uhrazeno',
    ];

    /** Co dokladu chybí, když jeho snímek nejde přečíst: v tabulce je jen číslo a datum plnění. */
    private const string DATA = 'údaje';

    private const string ROW_MISSING = 'Údaje dokladu do tabulky nejdou přečíst.';

    /** @param  LocalDate  $month  první den měsíce balíku */
    public function __construct(private DocumentsPart $files, private LocalDate $month) {}

    public function name(): string
    {
        return 'accountant_documents';
    }

    public function title(): string
    {
        return 'Vystavené doklady';
    }

    /**
     * Doklady balíku za měsíc `$month` podle data plnění, i s doplňky ({@see PackItems}). Volá se v kontextu firmy.
     *
     * @return Builder<Document>
     */
    public static function documents(LocalDate $month): Builder
    {
        return PackItems::of(self::records(), $month, DocumentSubject::NAME, self::DAY);
    }

    /** @return list<string> starší měsíce s dokladem, které účetní neodešly ({@see PackItems::unsentMonths()}) */
    public static function unsentMonths(LocalDate $month): array
    {
        return PackItems::unsentMonths(self::records(), $month, self::DAY);
    }

    /** @return Builder<Document> */
    private static function records(): Builder
    {
        return Document::query()->where('state', Document::ISSUED);
    }

    public function write(Actor $system, ExportArchive $archive): void
    {
        $company = $system->companyId ?? throw new LogicException('Export patří firmě.');
        /** @var array<string, string> $documents ID dokladu => datum plnění */
        $documents = CompanyContext::run($company, fn (): array => self::documents($this->month)->orderBy('seal_no')->pluck('taxable_date', 'id')->all());

        $rows = [];
        $carried = [];
        foreach ($documents as $id => $taxableDate) {
            $number = DocumentsPart::numberOf($company, $id);
            $taxable = LocalDate::fromString($taxableDate);
            $supplementFor = PackItems::supplementFor($taxable, $this->month);
            $row = ExportArchive::attempt(fn (): array => CompanyContext::run($company, fn (): array => self::row(Document::query()->findOrFail($id), $number)));
            if ($row === null) {
                $archive->missing(self::TABLE." ({$number})", self::ROW_MISSING);
            }
            $missing = [
                ...$this->files->add($system, $archive, $id, ($supplementFor === null ? self::FOLDER : self::SUPPLEMENT_FOLDER)."/{$number}"),
                ...($row === null ? [self::DATA] : []),
            ];
            $rows[] = [...($row ?? [CsvFile::text($number), CsvFile::date($taxableDate), '', '', '', '', '', '']), $supplementFor ?? '', PackItems::note($missing)];
            $carried[$id] = $missing;
        }
        $archive->addText(self::TABLE, CsvFile::of(self::HEADER, $rows));
        // Až s tabulkou: doklady části, která selhala, zabalené nejsou.
        foreach ($carried as $id => $missing) {
            $archive->carries(DocumentSubject::NAME, $id, $missing);
        }
    }

    /** @return list<string> */
    private static function row(Document $document, string $number): array
    {
        $buyer = $document->buyer_snapshot['name'] ?? null;
        $amount = function (string $key) use ($document): string {
            $value = $document->totals[$key] ?? null;

            return CsvFile::money(is_int($value) ? $value : throw new LogicException("Vystavený doklad nemá zapečetěnou částku `{$key}`."));
        };

        return [
            CsvFile::text($number),
            CsvFile::date($document->taxable_date),
            CsvFile::text(is_string($buyer) ? $buyer : null),
            $amount('base'),
            $amount('vat'),
            $amount('total'),
            $amount('payable'),
            self::STATES[DocumentBilling::state($document, Company::current()->today())->value],
        ];
    }
}
