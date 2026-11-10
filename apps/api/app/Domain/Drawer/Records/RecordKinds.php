<?php

namespace App\Domain\Drawer\Records;

use App\Domain\Actions\Actor;
use App\Domain\Actions\Rejection;
use App\Domain\Company\Membership;
use App\Domain\Company\MembershipRole;
use App\Domain\Documents\Totals\ExactAmount;
use App\Domain\Drawer\DrawerServiceProvider;
use App\Support\Registry\NamedRegistry;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use LogicException;
use ReflectionMethod;
use Throwable;

/**
 * Registr druhů záznamů šuplíku (pod {@see DrawerServiceProvider::RECORD_KINDS}) a jediná cesta,
 * kudy se záznamy čtou a sčítají: {@see search()}, {@see list()}, {@see read()}, {@see row()}
 * a {@see total()} najdou druh podle jména, jeho zdrojový dotaz zúží o pevnou hranici
 * {@see RecordKind::excluded()} a teprve pak ho druhu podají. Obecné čtení (#843) se podle druhu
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

        foreach ($this->all() as $kind) {
            self::requireExclusion($kind);
        }
    }

    /**
     * Dotaz na záznamy druhu ověřený proti jeho filtrům.
     *
     * @param  array<string, mixed>  $filters
     *
     * @throws Rejection druh registr nezná (text říká povolené druhy), nebo filtr mimo schéma druhu (text říká povolená pole)
     */
    public function query(string $kind, array $filters = [], bool $newestFirst = true, int $limit = RecordQuery::DEFAULT_LIMIT, ?string $cursor = null): RecordQuery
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

        return $kind->search($this->records($kind, $actor), $text, $query);
    }

    /**
     * Stránka záznamů druhu z dotazu podle jeho filtrů.
     *
     * @throws Rejection druh dotazu registr nezná, nebo kurzor není z předchozí stránky tohoto dotazu
     */
    public function list(RecordQuery $query, Actor $actor): RecordPage
    {
        $kind = $this->known($query->kind);

        return $kind->list($this->records($kind, $actor), $query);
    }

    /**
     * Celý záznam podle adresy, jak ji poslal model nebo mobil; `null`, když záznam není.
     *
     * @return array<string, mixed>|null
     *
     * @throws Rejection adresa nemá tvar `druh/uuid` nebo druh registr nezná (text říká povolené druhy); nic se nenačte
     */
    public function read(string $address, Actor $actor): ?array
    {
        $address = RecordAddress::parse($address);
        $kind = $this->known($address->kind);

        return $kind->read($this->records($kind, $actor), $address, $actor);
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

        $record = $this->records($kind, $actor)->find($address->id);

        return $record === null ? null : $kind->rowOf($record);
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

        if (! self::ownerActs($actor)) {
            throw new Rejection('totals_owner_only', 'Finance vidí jen vlastník firmy, nic se nespočítalo.');
        }
        $module = $this->known($kind);
        $summed = self::measure($module, $measure);
        $query = $this->query($kind, $filters);
        $amounts = $summed->amounts($this->records($module, $actor), $query);

        return new RecordTotal($kind, $measure, $query->filters, ExactAmount::sum($amounts), $summed->currency, count($amounts));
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
     * Míra druhu podle jména ze vstupu.
     *
     * @param  RecordKind<Model>  $kind
     *
     * @throws Rejection druh se nesčítá, nebo tuhle míru nemá; text říká, které má
     */
    private static function measure(RecordKind $kind, string $name): Measure
    {
        $names = [];

        foreach ($kind->measures() as $measure) {
            if ($measure->name === $name) {
                return $measure;
            }
            $names[] = $measure->name;
        }

        throw new Rejection(
            'unknown_measure',
            $names === []
                ? "Druh záznamu {$kind->name()} se nesčítá, nic se nespočítalo."
                : "Druh záznamu {$kind->name()} součet {$name} nemá, nic se nespočítalo. Sčítat jde: ".implode(', ', $names).'.',
            ['kind' => $kind->name(), 'measures' => $names],
        );
    }

    /** Ptá se vlastník firmy, sám nebo přes parťáka, který jedná za něj? Kdokoli jiný (člen, parťák sám za sebe, systém) ne. */
    private static function ownerActs(Actor $actor): bool
    {
        return $actor->actsForUser() && $actor->id !== null && Membership::activeFor($actor->id)?->role === MembershipRole::Owner;
    }

    /**
     * Záznamy druhu pro aktéra, už s pevnou hranicí.
     *
     * @param  RecordKind<Model>  $kind
     * @return Builder<Model>
     */
    private function records(RecordKind $kind, Actor $actor): Builder
    {
        self::requireCompanyOf($actor, $kind->name());

        return $kind->excluded($kind->source($actor), $actor);
    }

    /** Čte se jen ve firmě aktéra: jiný kontext (nebo žádný) je chyba volajícího, ne prázdný výsledek. */
    private static function requireCompanyOf(Actor $actor, string $kind): void
    {
        if (CompanyContext::active() !== $actor->companyId) {
            throw new LogicException("Záznamy druhu {$kind} jdou číst jen v CompanyContext::run() firmy aktéra.");
        }
    }

    /**
     * Pojistka proti opomenutí, ne důkaz hranice: čte zdroják `excluded()`, protože zvenčí se
     * prázdná hranice od hranice, která tomuhle aktérovi nic nevyřadila, nepozná. Druh se značkou
     * musí dotaz jen vrátit; druh bez značky na něm musí aspoň něco zavolat. Jestli vyřazuje to
     * pravé, hlídají testy druhu a review.
     *
     * @param  RecordKind<Model>  $kind
     */
    private static function requireExclusion(RecordKind $kind): void
    {
        $method = new ReflectionMethod($kind, 'excluded');
        $lines = is_string($method->getFileName()) ? file($method->getFileName()) : false;

        if ($lines === false || $method->getStartLine() === false || $method->getEndLine() === false) {
            throw new LogicException(sprintf('Zdroják %s::excluded() nejde přečíst, hranici nejde ověřit.', $kind::class));
        }

        $code = '';
        foreach (token_get_all('<?php '.implode('', array_slice($lines, $method->getStartLine() - 1, $method->getEndLine() - $method->getStartLine() + 1))) as $token) {
            $code .= is_array($token) ? (in_array($token[0], [T_COMMENT, T_DOC_COMMENT, T_WHITESPACE], true) ? '' : $token[1]) : $token;
        }

        $body = substr($code, (int) strpos($code, '{'));
        $query = '$'.$method->getParameters()[0]->getName();

        if (! $kind instanceof NothingToExclude) {
            if (! str_contains($body, "{$query}->")) {
                throw new LogicException(sprintf('Druh záznamu %s nic nevyřazuje a nemá značku %s s důvodem.', $kind->name(), NothingToExclude::class));
            }

            return;
        }

        if ($body !== "{return{$query};}") {
            throw new LogicException(sprintf('Druh záznamu %s nese značku %s, ale v excluded() dotaz jen nevrací; značku odeber.', $kind->name(), NothingToExclude::class));
        }
        if (trim($kind->nothingToExcludeBecause()) === '') {
            throw new LogicException(sprintf('Druh záznamu %s nese značku %s bez důvodu.', $kind->name(), NothingToExclude::class));
        }
    }
}
