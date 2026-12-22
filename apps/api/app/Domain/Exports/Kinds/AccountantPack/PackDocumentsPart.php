<?php

namespace App\Domain\Exports\Kinds\AccountantPack;

use App\Domain\Actions\Actor;
use App\Domain\Company\Company;
use App\Domain\Documents\Billing\BillingState;
use App\Domain\Documents\Billing\DocumentBilling;
use App\Domain\Documents\Document;
use App\Domain\Documents\Files\Subject\DocumentSubject;
use App\Domain\Exports\Archive\ExportArchive;
use App\Domain\Exports\CompanyExport;
use App\Domain\Exports\Parts\Documents\DocumentsPart;
use App\Domain\Exports\Parts\ExportPart;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\LocalDate;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Query\JoinClause;
use LogicException;

/**
 * Vystavené doklady balíku (faktury i dobropisy) podle data plnění: PDF a ISDOC stejně jako v exportu všech dat
 * ({@see DocumentsPart}) a tabulka se zapečetěnými součty, nic se nepřepočítává.
 *
 * Doklad s datem plnění v měsíci, který už zabalený je, jde do dalšího balíku jako doplněk: má vlastní složku a v tabulce
 * měsíc, za který je.
 */
final readonly class PackDocumentsPart implements ExportPart
{
    public const string TABLE = 'vydane-doklady.csv';

    private const string FOLDER = 'doklady';

    private const string SUPPLEMENT_FOLDER = 'doplnek';

    private const array HEADER = ['Číslo', 'DUZP', 'Odběratel', 'Základ', 'DPH', 'Celkem', 'Stav úhrady', 'Doplněk za měsíc'];

    /** @var array<value-of<BillingState>, string> dobropis vlastní úhradu nemá */
    private const array STATES = [
        BillingState::None->value => '',
        BillingState::Payable->value => 'k úhradě',
        BillingState::Overdue->value => 'po splatnosti',
        BillingState::Paid->value => 'uhrazeno',
    ];

    private const string ROW_MISSING = 'Doklad v tabulce chybí, jeho údaje nejdou přečíst.';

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
     * Doklady balíku za měsíc `$month`: s datem plnění v něm a doplňky. Doplněk je starší doklad, jehož měsíc už zabalený
     * je a který nenese balík jiného měsíce. Co balík nese, říká jeho zapsaný obsah, ne časy: doklad, který balík minul
     * (vystavený později nebo bez PDF), přijde příště a znovu složený balík svůj doplněk neztratí. Volá se v kontextu firmy.
     *
     * @return Builder<Document>
     */
    public static function documents(LocalDate $month): Builder
    {
        $packs = fn (QueryBuilder $query): QueryBuilder => $query->from('company_exports as pack')->selectRaw('1')->whereColumn('pack.company_id', 'documents.company_id')
            ->where('pack.kind', AccountantPack::NAME)->where('pack.state', CompanyExport::READY);
        $carriers = fn (QueryBuilder $query): QueryBuilder => $packs($query)->join('company_export_items as item', function (JoinClause $join): void {
            $join->on('item.company_id', '=', 'pack.company_id')->on('item.export_id', '=', 'pack.id');
        })->where('item.item_type', DocumentSubject::NAME)->whereColumn('item.item_id', 'documents.id');

        return Document::query()->where('state', Document::ISSUED)->where(fn (Builder $wanted) => $wanted
            ->where(fn (Builder $own) => $own->where('taxable_date', '>=', (string) $month)->where('taxable_date', '<', (string) AccountantPack::next($month)))
            ->orWhere(fn (Builder $supplement) => $supplement->where('taxable_date', '<', (string) $month)
                ->whereExists(fn (QueryBuilder $query) => $packs($query)->whereRaw("pack.month = date_trunc('month', documents.taxable_date)::date"))
                ->where(fn (Builder $kept) => $kept
                    ->whereExists(fn (QueryBuilder $query) => $carriers($query)->where('pack.month', (string) $month))
                    ->orWhereNotExists(fn (QueryBuilder $query) => $carriers($query)->where('pack.month', '<>', (string) $month)))));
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
            $supplementFor = $taxable->compare($this->month) < 0 ? AccountantPack::spoken($taxable) : null;
            $row = ExportArchive::attempt(fn (): array => CompanyContext::run($company, fn (): array => self::row(Document::query()->findOrFail($id), $number)));
            if ($row === null) {
                $archive->missing(self::TABLE." ({$number})", self::ROW_MISSING);
            } else {
                $rows[] = [...$row, $supplementFor ?? ''];
            }
            if ($this->files->add($system, $archive, $id, ($supplementFor === null ? self::FOLDER : self::SUPPLEMENT_FOLDER)."/{$number}")) {
                $carried[] = $id;
            }
        }
        $archive->addText(self::TABLE, CsvFile::of(self::HEADER, $rows));
        // Až s tabulkou: doklady části, která selhala, zabalené nejsou.
        foreach ($carried as $id) {
            $archive->carries(DocumentSubject::NAME, $id);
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
            self::STATES[DocumentBilling::state($document, Company::current()->today())->value],
        ];
    }
}
