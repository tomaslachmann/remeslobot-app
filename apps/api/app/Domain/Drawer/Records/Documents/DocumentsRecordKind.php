<?php

namespace App\Domain\Drawer\Records\Documents;

use App\Domain\Actions\Actor;
use App\Domain\Company\CompanyRoles;
use App\Domain\Drawer\Records\AppOnlyKind;
use App\Domain\Drawer\Records\CarriesMoney;
use App\Domain\Drawer\Records\FilterSchema;
use App\Domain\Drawer\Records\Invoices\InvoiceBilling;
use App\Domain\Drawer\Records\OwnerOnly;
use App\Domain\Drawer\Records\Quotes\QuoteFacts;
use App\Domain\Drawer\Records\RecordAddress;
use App\Domain\Drawer\Records\RecordKind;
use App\Domain\Drawer\Records\RecordPage;
use App\Domain\Drawer\Records\RecordQuery;
use App\Domain\Drawer\Records\RecordRow;
use App\Domain\Drawer\Records\TextQuery;
use App\Domain\Quotes\Quote;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use LogicException;
use WeakMap;

/**
 * Druh záznamu `documents` (#2066): pohled „Vše“ v přihrádce Doklady, vystavené faktury a nabídky jedním výpisem od
 * nejnovějšího (faktura podle vystavení, nabídka podle vzniku). Řádek je přesně řádek druhu `invoices` nebo `quotes`
 * ({@see InvoiceBilling::row()}, {@see QuoteFacts::row()}), tedy s adresou toho druhu: ťuknutí vede na jeho detail.
 * Druh nemá vlastní záznam, proto `read()` nic nevrací, a nehledá se v něm: hledá se v druzích samých.
 *
 * Je jen pro aplikaci ({@see AppOnlyKind}): Bára čte doklady přímo u jejich druhů. Druh jako jejich sjednocení
 * ({@see DocumentListing}) nese peníze ({@see CarriesMoney}) a čte ho jen vlastník ({@see OwnerOnly}) stejně jako
 * oba druhy, ze kterých se skládá. Dobropisy a doklady plateb v pohledu nejsou: aplikace pro ně zatím nemá detail.
 * Počet všech dokladů je údaj na dlaždici přihrádky.
 *
 * @implements RecordKind<DocumentListing>
 */
final readonly class DocumentsRecordKind implements AppOnlyKind, CarriesMoney, OwnerOnly, RecordKind
{
    public const string NAME = 'documents';

    /**
     * Řádky dokladů, které vrátil dotaz ze {@see source()}, načtené naráz pro celou stránku.
     *
     * @var WeakMap<DocumentListing, RecordRow>
     */
    private WeakMap $rows;

    public function __construct(private InvoiceBilling $billing)
    {
        $this->rows = new WeakMap;
    }

    public function name(): string
    {
        return self::NAME;
    }

    public function section(): string
    {
        return 'documents';
    }

    public function filters(): FilterSchema
    {
        return new FilterSchema;
    }

    public function source(Actor $actor): Builder
    {
        return DocumentListing::documents()->afterQuery(function (Collection $result): void {
            /** @var list<DocumentListing> $listed */
            $listed = array_values($result->all());
            $this->load($listed);
        });
    }

    public function search(Builder $records, TextQuery $text, RecordQuery $query): RecordPage
    {
        throw new LogicException('V druhu documents se nehledá, hledá se v druzích faktur a nabídek.');
    }

    public function list(Builder $records, RecordQuery $query): RecordPage
    {
        return $query->page($records, fn (DocumentListing $listing) => $this->rowOf($listing), 'listed_at');
    }

    public function read(Builder $records, RecordAddress $address, Actor $actor): ?array
    {
        return null;
    }

    public function rowOf(Model $record): RecordRow
    {
        return $this->rows[$record] ?? throw new LogicException('Doklad nepřišel z dotazu druhu, řádek není načtený.');
    }

    public function measures(): array
    {
        return [];
    }

    /** Pojistka za {@see OwnerOnly}: kdo není vlastník, nedostane žádný doklad, ani kdyby registr odmítnutí minul. */
    public function excluded(Builder $query, Actor $actor): Builder
    {
        return CompanyRoles::ownerActs($actor) ? $query : $query->whereKey([]);
    }

    /**
     * Řádky dokladů stránky: faktury a nabídky se načtou každé naráz (stav úhrady, zákazník), ne po řádcích. ID je UUID,
     * proto doklad patří jen jednomu z nich.
     *
     * @param  list<DocumentListing>  $listed
     */
    private function load(array $listed): void
    {
        $ids = array_map(fn (DocumentListing $listing) => $listing->id, $listed);
        $rows = [];
        foreach ($this->billing->attach(InvoiceBilling::issued()->whereKey($ids))->get() as $invoice) {
            $rows[$invoice->id] = $this->billing->row($invoice);
        }
        /** @var list<Quote> $quotes */
        $quotes = array_values(Quote::query()->whereKey($ids)->get()->all());
        foreach (QuoteFacts::load($quotes) as $id => $facts) {
            $rows[$id] = $facts->row();
        }
        foreach ($listed as $listing) {
            $this->rows[$listing] = $rows[$listing->id] ?? throw new LogicException("Doklad {$listing->id} není ani vystavená faktura, ani nabídka.");
        }
    }
}
