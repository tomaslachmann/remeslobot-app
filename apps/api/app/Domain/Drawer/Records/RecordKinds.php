<?php

namespace App\Domain\Drawer\Records;

use App\Domain\Actions\Actor;
use App\Domain\Actions\Rejection;
use App\Domain\Company\CompanyRoles;
use App\Domain\Documents\Totals\ExactAmount;
use App\Domain\Drawer\DrawerServiceProvider;
use App\Support\Registry\NamedRegistry;
use App\Support\Tenancy\CompanyContext;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use LogicException;
use Throwable;

/**
 * Registr druhů záznamů šuplíku (pod {@see DrawerServiceProvider::RECORD_KINDS}) a jediná cesta,
 * kudy se záznamy čtou a sčítají: {@see search()}, {@see list()}, {@see read()}, {@see row()}
 * a {@see total()} najdou druh podle jména, jeho zdrojový dotaz zúží o pevnou hranici
 * {@see RecordKind::excluded()} (a o to, co se Báře nenabízí, {@see OfferedRecords}) a teprve pak ho druhu podají. Obecné čtení (#843) se podle druhu
 * nevětví: schéma výpisu skládá z {@see names()} a {@see RecordKind::filters()}, takže nový druh
 * stačí zaregistrovat.
 *
 * Registr nevznikne, a aplikace tak nenastartuje, když některý druh nechává hranici mlčky
 * prázdnou: buď dotaz zužuje, nebo nese značku {@see NothingToExclude} s důvodem.
 *
 * @extends NamedRegistry<RecordKind<Model>>
 */
final class RecordKinds extends NamedRegistry
{
    /**
     * @param  iterable<mixed>  $items
     *
     * @throws LogicException druh bez vyřazování i bez značky, nebo značka, která neplatí
     */
    public function __construct(iterable $items)
    {
        parent::__construct($items);

        foreach (parent::all() as $kind) {
            ExclusionCheck::enforce($kind);
        }
    }

    /** Druhy, které vidí i model: druh jen pro aplikaci ({@see AppOnlyKind}) ve výčtu není, {@see find()} ho zná. */
    public function all(): array
    {
        return array_values(array_filter(parent::all(), fn (RecordKind $kind) => ! $kind instanceof AppOnlyKind));
    }

    public function names(): array
    {
        return array_map(fn (RecordKind $kind) => $kind->name(), $this->all());
    }

    /**
     * Dotaz na záznamy druhu ověřený proti jeho filtrům; bez směru (`$newestFirst = null`) od nejnovějšího.
     *
     * @param  array<string, mixed>  $filters
     *
     * @throws Rejection druh registr nezná (text říká povolené druhy), nebo filtr mimo schéma druhu (text říká povolená pole)
     */
    public function query(string $kind, array $filters = [], ?bool $newestFirst = null, int $limit = RecordQuery::DEFAULT_LIMIT, ?string $cursor = null): RecordQuery
    {
        return RecordQuery::of($kind, $this->known($kind)->filters(), $filters, $newestFirst, $limit, $cursor);
    }

    /**
     * Záznamy druhu z dotazu, které odpovídají textu a filtrům: nejvýš `limit` řádků od nejlepší
     * shody a počet všech shod.
     *
     * @throws Rejection druh dotazu registr nezná
     */
    public function search(TextQuery $text, RecordQuery $query, Actor $actor): RecordPage
    {
        $kind = $this->known($query->kind);

        return OfferedRecords::page($kind, $this->records($kind, $actor), $actor, $query, $kind->list(...), fn (Builder $records) => $kind->search($records, $text, $query), $text);
    }

    /**
     * Stránka záznamů druhu z dotazu podle jeho filtrů.
     *
     * @throws Rejection druh dotazu registr nezná, nebo kurzor není z předchozí stránky tohoto dotazu
     */
    public function list(RecordQuery $query, Actor $actor): RecordPage
    {
        $kind = $this->known($query->kind);

        return OfferedRecords::page($kind, $this->records($kind, $actor), $actor, $query, $kind->list(...));
    }

    /**
     * Celý záznam podle adresy pro aplikaci, i s tím, co druh dal jen ke kreslení ({@see AppOnly});
     * `null`, když záznam není. Pro model je {@see readForModel()}.
     *
     * @return array<string, mixed>|null
     *
     * @throws Rejection adresa nemá tvar `druh/uuid` nebo druh registr nezná (text říká povolené druhy); nic se nenačte
     */
    public function read(string $address, Actor $actor): ?array
    {
        return $this->readAs($address, $actor, AppOnly::unwrap(...));
    }

    /**
     * Celý záznam podle adresy, jak ji poslal model, bez toho, co druh dal jen aplikaci ke kreslení.
     *
     * @return array<string, mixed>|null
     *
     * @throws Rejection jako {@see read()}
     */
    public function readForModel(string $address, Actor $actor): ?array
    {
        return $this->readAs($address, $actor, AppOnly::strip(...));
    }

    /**
     * Řádek záznamu podle adresy, jak ji poslal model, i s tím, co záznam dosazuje do věty Báry
     * (#845); `null`, když záznam není. Platí pro něj totéž co pro {@see read()}: firma aktéra,
     * zdroj druhu (návštěvy jen toho, za koho se čte) i pevná hranice.
     *
     * @throws Rejection adresa nemá tvar `druh/uuid` nebo druh registr nezná (text říká povolené druhy); nic se nenačte
     */
    public function row(string $address, Actor $actor): ?RecordRow
    {
        $address = RecordAddress::parse($address);
        $kind = $this->known($address->kind);

        $record = OfferedRecords::readable($kind, $this->records($kind, $actor), $actor)->find($address->id);

        return $record === null ? null : $kind->rowOf($record);
    }

    /**
     * Čeho se čtení záznamu týká v logu událostí: adresa agregátu, na který se zapisují jeho události (paměť nástrojů
     * podle toho pozná změnu, #2137). U druhu bez {@see WritesOnOtherAggregate} je to záznam sám.
     *
     * @throws Rejection druh registr nezná
     */
    public function touchedBy(RecordAddress $address): RecordAddress
    {
        $kind = $this->known($address->kind);

        return $kind instanceof WritesOnOtherAggregate ? $kind->aggregateOf($address) : $address;
    }

    /**
     * Součet míry druhu nad záznamy, které odpovídají filtrům (#922): sčítá kód, ne model. Částky
     * dává míra ({@see Measure}) ze záznamů za pevnou hranicí a sečtou se stejnou celočíselnou
     * aritmetikou jako doklady ({@see ExactAmount}).
     *
     * Součty jsou finance a ty vidí jen vlastník (zakladatel 9. 11. 2026: „Finance jen majitel“).
     * Hlídá to registr, ne volající: kdo součet počítá jakoukoli cestou, hranici minout nemůže,
     * stejně jako `excluded()` při čtení. Odmítnutí přijde dřív, než se cokoli načte.
     *
     * @param  array<string, mixed>  $filters
     *
     * @throws Rejection neptá se vlastník; druh registr nezná; druh se nesčítá nebo tuhle míru nemá (text říká, které má); filtr mimo schéma druhu
     */
    public function total(string $kind, string $measure, array $filters, Actor $actor): RecordTotal
    {
        self::requireCompanyOf($actor, $kind);

        if (! CompanyRoles::ownerActs($actor)) {
            throw new Rejection('totals_owner_only', 'Finance vidí jen vlastník firmy, nic se nespočítalo.');
        }
        $module = $this->known($kind);
        $summed = Measure::named($module, $measure);
        $query = $this->query($kind, $filters);
        $all = $this->records($module, $actor);
        $records = OfferedRecords::of($module, $all->clone(), $actor);
        $amounts = $summed->amounts($records->clone(), $query);
        $hidden = OfferedRecords::keeps($module, $actor) ? count($summed->amounts($all, $query)) - count($amounts) : 0;
        $notes = [...$summed->notes($records, $query), ...OfferedRecords::notes($hidden)];

        return new RecordTotal($kind, $measure, $query->filters, ExactAmount::sum($amounts), $summed->currencyFor($query), count($amounts), $notes);
    }

    /**
     * Součet podle `total_id` ({@see RecordTotal::id()}), spočítaný znovu týmž dotazem: hodnota je
     * vždy z dnešních záznamů, ne z toho, co kdo o součtu dřív řekl.
     *
     * @throws Rejection ID není ze součtu; jinak totéž co {@see total()}
     */
    public function totalById(string $totalId, Actor $actor): RecordTotal
    {
        ['kind' => $kind, 'measure' => $measure, 'filters' => $filters] = RecordTotal::parse($totalId);

        return $this->total($kind, $measure, $filters, $actor);
    }

    /**
     * Proč aktér záznamy druhu číst nesmí; `null`, když smí. Druh se značkou {@see OwnerOnly} čte jen vlastník:
     * člen ani aktér bez uživatele (Hlídač) nedostane tichou prázdnou stránku, ale tohle odmítnutí. Neznámý druh
     * tu odmítnutí nemá, to řekne až čtení.
     */
    public function refusal(string $kind, Actor $actor): ?Rejection
    {
        return $this->find($kind) instanceof OwnerOnly && ! CompanyRoles::ownerActs($actor)
            ? new Rejection('records_owner_only', "Záznamy druhu {$kind} vidí jen vlastník firmy, nic se nenačetlo. Řekni řemeslníkovi, že tohle vidí jen vlastník; neříkej, že nic není.", ['kind' => $kind], personReason: 'Tohle vidí jen vlastník firmy.')
            : null;
    }

    /** Sčítá se druh `$kind` (má míry pro `get_total`)? Jeho záznamy nesou peníze. Neznámý druh ne. */
    public function measured(string $kind): bool
    {
        return ($this->find($kind)?->measures() ?? []) !== [];
    }

    /**
     * Nesou záznamy druhu `$kind` peníze? Druh, který se sčítá, vždy; jinak druh se značkou {@see CarriesMoney}
     * (platby, dobropisy). Neznámý druh ne.
     */
    public function carriesMoney(string $kind): bool
    {
        return $this->measured($kind) || $this->find($kind) instanceof CarriesMoney;
    }

    protected function kind(): string
    {
        return 'Druh záznamu';
    }

    protected function type(): string
    {
        return RecordKind::class;
    }

    /** Jméno druhu přichází ze vstupu (adresa, volání nástroje), proto je neznámý druh odmítnutí. */
    protected function missing(string $name): Throwable
    {
        return $this->unknown($name);
    }

    /**
     * Druh podle jména ze vstupu.
     *
     * @return RecordKind<Model>
     *
     * @throws Rejection druh registr nezná; text říká povolené druhy
     */
    private function known(string $name): RecordKind
    {
        return $this->find($name) ?? throw $this->unknown($name);
    }

    private function unknown(string $name): Rejection
    {
        $allowed = $this->names() === [] ? 'Žádné druhy záznamů zatím nejsou.' : 'Povolené druhy: '.implode(', ', $this->names()).'.';

        return new Rejection('unknown_record_kind', "Druh záznamu {$name} neexistuje, nic se nenačetlo. {$allowed}", ['kinds' => $this->names()]);
    }

    /**
     * @param  Closure(array<string, mixed>): array<string, mixed>  $view  pohled na hodnoty jen pro aplikaci
     * @return array<string, mixed>|null
     *
     * @throws Rejection adresa nemá tvar `druh/uuid` nebo druh registr nezná
     */
    private function readAs(string $address, Actor $actor, Closure $view): ?array
    {
        $address = RecordAddress::parse($address);
        $kind = $this->known($address->kind);
        $record = $kind->read(OfferedRecords::readable($kind, $this->records($kind, $actor), $actor), $address, $actor);

        return $record === null ? null : $view($record);
    }

    /**
     * Záznamy druhu pro aktéra, už s pevnou hranicí.
     *
     * @param  RecordKind<Model>  $kind
     * @return Builder<Model>
     *
     * @throws Rejection druh čte jen vlastník a aktér jím není ({@see refusal()})
     */
    private function records(RecordKind $kind, Actor $actor): Builder
    {
        self::requireCompanyOf($actor, $kind->name());
        $refusal = $this->refusal($kind->name(), $actor);
        if ($refusal !== null) {
            throw $refusal;
        }

        return $kind->excluded($kind->source($actor), $actor);
    }

    /** Čte se jen ve firmě aktéra: jiný kontext (nebo žádný) je chyba volajícího, ne prázdný výsledek. */
    private static function requireCompanyOf(Actor $actor, string $kind): void
    {
        if (CompanyContext::active() !== $actor->companyId) {
            throw new LogicException("Záznamy druhu {$kind} jdou číst jen v CompanyContext::run() firmy aktéra.");
        }
    }
}
