<?php

namespace App\Domain\Exports\Parts;

use App\Domain\Actions\Actor;
use App\Domain\Company\Company;
use App\Domain\Drawer\Records\RecordAddress;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\IsoTimeRange;
use App\Support\Time\Timezone;
use Closure;
use DateTimeInterface;
use Generator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * JSON soubor záznamů firmy v exportu (#1621): jedno pole, na řádek jeden záznam od nejstaršího; bez záznamů `[]`.
 * Který záznam má jaká pole, říká část; tvar souborů popisuje `docs/architektura/export-dat.md`.
 *
 * Čte po dávkách podle ID, každou ve vlastním kontextu firmy aktéra, takže transakce nevisí po celé skládání a cizí
 * firmu nevydá ani `BelongsToCompany`, ani RLS.
 *
 * Čte se až při zápisu: {@see self::chunks()} dává soubor po dávkách rovnou archivu, v paměti je nejvýš jedna.
 * {@see self::json()} ho složí celý v paměti; na záznamy (tisíce řádků, odhadem jednotky až desítky MB) to stačí,
 * na zprávy ne.
 */
final class RecordsFile
{
    public const int CHUNK = 200;

    private readonly string $companyId;

    /** @var list<Closure(): Generator<int, list<string>>> dávky záznamů přidaných dotazů, každý záznam už jako JSON */
    private array $sources = [];

    public function __construct(Actor $system)
    {
        $this->companyId = $system->companyId ?? throw new LogicException('Export patří firmě.');
    }

    /**
     * Připojí záznamy dotazu; přečtou se až při zápisu souboru. Klíč modelu musí být UUID (v7, takže pořadí podle něj je pořadí vzniku).
     *
     * @template TModel of Model
     *
     * @param  Closure(): Builder<TModel>  $query  dotaz bez řazení; volá se v kontextu firmy pro každou dávku znovu
     * @param  Closure(Collection<int, TModel>, Timezone): list<array<string, mixed>>  $records  záznamy dávky v jejím pořadí; pásmo je pásmo firmy
     */
    public function add(Closure $query, Closure $records): self
    {
        $this->sources[] = fn (): Generator => $this->pages($query, $records);

        return $this;
    }

    /**
     * Připojí záznamy, které část skládá sama po dávkách (výčet souborů, #1622); čtou se až při zápisu souboru.
     *
     * @param  Closure(): iterable<list<array<string, mixed>>>  $pages
     */
    public function addPages(Closure $pages): self
    {
        $this->sources[] = function () use ($pages): Generator {
            foreach ($pages() as $page) {
                yield array_map(self::encode(...), $page);
            }
        };

        return $this;
    }

    /**
     * Text souboru po dávkách, k zápisu do archivu bez skládání v paměti.
     *
     * @return Generator<int, string>
     */
    public function chunks(): Generator
    {
        $empty = true;
        foreach ($this->sources as $source) {
            foreach ($source() as $page) {
                if ($page !== []) {
                    yield ($empty ? "[\n" : ",\n").implode(",\n", $page);
                    $empty = false;
                }
            }
        }
        yield $empty ? "[]\n" : "\n]\n";
    }

    public function json(): string
    {
        return implode('', iterator_to_array($this->chunks(), false));
    }

    /**
     * Záznamy dotazu po dávkách. Mezi dávkami není otevřená transakce ani kontext firmy.
     *
     * @template TModel of Model
     *
     * @param  Closure(): Builder<TModel>  $query
     * @param  Closure(Collection<int, TModel>, Timezone): list<array<string, mixed>>  $records
     * @return Generator<int, list<string>>
     */
    private function pages(Closure $query, Closure $records): Generator
    {
        $after = null;
        do {
            [$encoded, $after] = CompanyContext::run($this->companyId, function () use ($query, $records, $after): array {
                $page = $query();
                $key = $page->getModel()->getQualifiedKeyName();
                if ($after !== null) {
                    $page->where($key, '>', $after);
                }
                $models = $page->orderBy($key)->limit(self::CHUNK)->get();
                $last = $models->count() === self::CHUNK ? $models->last()?->getKey() : null;

                return [array_map(self::encode(...), $records($models, Company::current()->timezone)), is_string($last) ? $last : null];
            });
            yield $encoded;
        } while ($after !== null);
    }

    /** Trvalá adresa záznamu `druh/uuid` ({@see RecordAddress}), kterou na sebe záznamy v souborech odkazují. */
    public static function address(string $kind, ?string $id): ?string
    {
        return $id === null ? null : (new RecordAddress($kind, $id))->toString();
    }

    /** Okamžik v ISO 8601 s posunem pásma firmy. */
    public static function instant(?DateTimeInterface $at, Timezone $timezone): ?string
    {
        return $at === null ? null : IsoTimeRange::instantIn($at, $timezone);
    }

    /** @param  array<string, mixed>  $record */
    private static function encode(array $record): string
    {
        return json_encode($record, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
