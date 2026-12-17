<?php

namespace App\Domain\Drawer\Records;

use App\Domain\Actions\Rejection;
use App\Domain\Ai\SchemaValidator;
use App\Domain\People\Merge\PersonMerge;
use App\Support\Time\LocalDate;
use App\Support\Time\Timezone;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Expression;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Str;
use InvalidArgumentException;
use JsonException;
use LogicException;

/**
 * Dotaz na záznamy jednoho druhu: filtry, směr, limit a kurzor. Vzniká jen přes {@see of()}
 * (běžně {@see RecordKinds::query()}), takže filtry vždy odpovídají schématu druhu.
 *
 * Výpis je podle času záznamu, od nejnovějšího nebo od nejstaršího; podle čeho se čas bere, říká
 * druh ({@see page()}), a druh se může nabídnout i abecedně ({@see ascending()}). Hledání textem
 * řadí podle shody ({@see top()}).
 */
final readonly class RecordQuery
{
    public const int DEFAULT_LIMIT = 20;

    public const int MAX_LIMIT = 50;

    private const string BAD_CURSOR = 'Kurzor není z předchozí stránky tohoto dotazu, nic se nenačetlo. Pošli next_cursor tak, jak přišel, se stejnými filtry a řazením, nebo začni bez něj.';

    /**
     * @param  array<string, mixed>  $filters
     */
    private function __construct(
        public string $kind,
        public array $filters,
        public bool $newestFirst,
        public int $limit,
        public ?string $cursor,
        /** Směr si dotaz řekl sám (`sort` v `list_records`), ne že platí výchozí od nejnovějšího. */
        public bool $directionChosen,
    ) {}

    /**
     * Dotaz ověřený proti filtrům druhu stejným validátorem jako vstup nástrojů
     * ({@see SchemaValidator}). Limit se drží v mezích 1 až {@see MAX_LIMIT}. Bez směru
     * (`$newestFirst = null`) jde výpis od nejnovějšího a druh může nabídnout vlastní pořadí.
     *
     * @param  string  $kind  jméno druhu, kterému patří `$schema`
     * @param  array<string, mixed>  $filters
     *
     * @throws Rejection filtr mimo schéma druhu; text říká povolená pole
     */
    public static function of(string $kind, FilterSchema $schema, array $filters = [], ?bool $newestFirst = null, int $limit = self::DEFAULT_LIMIT, ?string $cursor = null): self
    {
        $violations = SchemaValidator::violations($schema->toJson(), json_encode((object) $filters, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));

        if ($violations !== []) {
            $fields = $schema->fields() === [] ? 'žádná' : implode(', ', $schema->fields());

            throw new Rejection(
                'invalid_record_filter',
                "Druh záznamu {$kind} takhle filtrovat nejde, nic se nenačetlo. Povolená pole: {$fields}. ".implode('; ', $violations),
                ['kind' => $kind, 'fields' => $schema->fields()],
            );
        }

        return new self($kind, $filters, $newestFirst ?? true, max(1, min($limit, self::MAX_LIMIT)), $cursor, $newestFirst !== null);
    }

    /** Tentýž dotaz vzestupně, pro výpis, který nejde od nejnovějšího (abecední výpis lidí). */
    public function ascending(): self
    {
        return new self($this->kind, $this->filters, false, $this->limit, $this->cursor, $this->directionChosen);
    }

    /** Hodnota filtru, `null` když ho dotaz nemá. */
    public function filter(string $field): mixed
    {
        return $this->filters[$field] ?? null;
    }

    /**
     * Člověk z filtru {@see FilterSchema::PERSON}, `null` když ho dotaz nemá. Staré ID sloučeného člověka (Bára ho má
     * v historii rozhovoru, aplikace v dřívějším výpisu) vede na výsledného ({@see PersonMerge::currentId()}, #1113),
     * jediné místo pro všechny druhy, které podle člověka filtrují.
     */
    public function personId(): ?string
    {
        $id = $this->filter(FilterSchema::PERSON);

        return is_string($id) ? PersonMerge::currentId($id) : null;
    }

    /**
     * Období z filtrů {@see FilterSchema::FROM} a {@see FilterSchema::TO} (nebo jiné dvojice mezí druhu, splatnost faktury)
     * jako okamžiky v pásmu firmy: od půlnoci prvního dne včetně, do konce posledního dne (vylučující); `null`, když
     * dotaz tu mez nemá. Jediné místo převodu, ať „do dne včetně“ znamená u každého druhu totéž.
     *
     * @return array{CarbonImmutable|null, CarbonImmutable|null}
     */
    public function period(Timezone $timezone, string $fromField = FilterSchema::FROM, string $toField = FilterSchema::TO): array
    {
        $day = fn (string $field): ?LocalDate => is_string($value = $this->filter($field)) ? LocalDate::fromString($value) : null;
        $from = $day($fromField);
        $to = $day($toField);

        return [
            $from === null ? null : $timezone->days($from, $from)->start,
            $to === null ? null : $timezone->days($to, $to)->end,
        ];
    }

    /**
     * Nejvýš `limit` řádků dotazu v pořadí, které mu dal druh (hledání textem řadí podle shody),
     * a počet všech shod, aby šlo říct, kolik jich zbývá. Bez kurzoru: kdo chce dál, zúží dotaz.
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query  dotaz druhu zúžený o text a filtry, s vlastním řazením
     * @param  Closure(TModel): RecordRow  $row
     */
    public function top(Builder $query, Closure $row): RecordPage
    {
        $count = (clone $query)->reorder()->count();

        return new RecordPage(array_values($query->limit($this->limit)->get()->map($row)->all()), $count);
    }

    /**
     * Stránka výpisu podle času záznamu: řadí podle něj a při shodě podle klíče, takže pořadí je
     * vždy stejné a stránky se nepřekrývají ani nic nevynechají. Řazení, které dotaz už má,
     * nahradí. Záznam bez času se řadí jako nejnovější (pořadí Postgresu). Počet je za celý dotaz
     * bez kurzoru. Klíč modelu musí být UUID.
     *
     * Čas je buď sloupec modelu (`$column`), nebo výraz (`$expression`, třeba začátek rozsahu
     * z připojené tabulky); u výrazu je `$column` alias, pod kterým se jeho hodnota čte z řádku.
     * Obojí je text z kódu druhu, nikdy ze vstupu.
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query  dotaz druhu zúžený o filtry
     * @param  Closure(TModel): RecordRow  $row
     * @param  literal-string  $column
     * @param  literal-string|null  $expression
     *
     * @throws Rejection kurzor není z předchozí stránky tohoto dotazu
     */
    public function page(Builder $query, Closure $row, string $column = 'created_at', ?string $expression = null): RecordPage
    {
        if (preg_match('/^[a-z_][a-z0-9_]*$/', $column) !== 1) {
            throw new InvalidArgumentException("Neplatný název sloupce řazení: {$column}.");
        }

        $order = $expression ?? $column;
        // Kurzor se ověří dřív, než se cokoli načte.
        $position = $this->position($order);
        $count = (clone $query)->reorder()->count();
        $by = $expression === null ? $query->qualifyColumn($column) : new Expression($expression);
        $key = $query->getModel()->getQualifiedKeyName();
        $newestFirst = $this->newestFirst;
        [$direction, $operator] = $newestFirst ? ['desc', '<'] : ['asc', '>'];

        if ($expression !== null) {
            if ($query->getQuery()->columns === null) {
                $query->select($query->qualifyColumn('*'));
            }
            $query->addSelect(new Expression("{$expression} as {$column}"));
        }

        if ($position !== null) {
            [$value, $id] = $position;
            // Postgres řadí null jako největší hodnotu: sestupně je první, vzestupně poslední.
            $query->where(function (Builder $after) use ($by, $key, $operator, $value, $id, $newestFirst): void {
                if ($value === null) {
                    $after->where(fn (Builder $tie) => $tie->whereNull($by)->where($key, $operator, $id));
                    if ($newestFirst) {
                        $after->orWhereNotNull($by);
                    }

                    return;
                }

                $after->where($by, $operator, $value)
                    ->orWhere(fn (Builder $tie) => $tie->where($by, '=', $value)->where($key, $operator, $id));
                if (! $newestFirst) {
                    $after->orWhereNull($by);
                }
            });
        }

        $models = $query->reorder()->orderBy($by, $direction)->orderBy($key, $direction)->limit($this->limit + 1)->get();
        $shown = $models->take($this->limit);
        $last = $models->count() > $this->limit ? $shown->last() : null;

        if ($last === null) {
            return new RecordPage(array_values($shown->map($row)->all()), $count);
        }

        $value = $last->getRawOriginal($column);
        $id = $last->getKey();
        if (! (is_int($value) || is_string($value) || $value === null) || ! is_string($id)) {
            throw new LogicException("Stránkovat jde jen podle času nebo čísla a s klíčem UUID, ne podle {$order}.");
        }

        return new RecordPage(array_values($shown->map($row)->all()), $count, $this->cursorAfter($value, $id, $order));
    }

    /**
     * Kurzor za řádkem, pro druh, který stránkuje sám (dotaz, na který {@see page()} nestačí).
     * Je podepsaný a platí jen pro tentýž dotaz: druh, filtry, směr a řazení.
     *
     * @param  int|string|null  $value  hodnota, podle které se řadí, jak ji vrátila databáze
     * @param  string  $id  klíč řádku (UUID)
     * @param  string  $order  podle čeho se řadí (sloupec nebo výraz)
     *
     * @throws LogicException klíč není UUID
     */
    public function cursorAfter(int|string|null $value, string $id, string $order): string
    {
        if (! Str::isUuid($id)) {
            throw new LogicException("Stránkovat jde jen s klíčem UUID, ne {$id}.");
        }

        $payload = json_encode([$value, $id], JSON_THROW_ON_ERROR);

        return self::encode($payload).'.'.self::encode($this->signature($payload, $order));
    }

    /**
     * Místo, za kterým stránka pokračuje: hodnota řazení a klíč posledního řádku předchozí
     * stránky; `null`, když dotaz kurzor nemá.
     *
     * @param  string  $order  podle čeho se řadí, stejně jako v {@see cursorAfter()}
     * @return array{int|string|null, string}|null
     *
     * @throws Rejection kurzor je zkomolený, cizí, nebo z dotazu s jinými filtry či řazením
     */
    public function position(string $order): ?array
    {
        if ($this->cursor === null) {
            return null;
        }

        $parts = explode('.', $this->cursor);
        $payload = count($parts) === 2 ? self::decode($parts[0]) : null;
        $signature = count($parts) === 2 ? self::decode($parts[1]) : null;

        if ($payload === null || $signature === null || ! hash_equals($this->signature($payload, $order), $signature)) {
            throw new Rejection('invalid_record_cursor', self::BAD_CURSOR);
        }

        try {
            $decoded = json_decode($payload, true, 4, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $decoded = null;
        }

        if (! is_array($decoded) || count($decoded) !== 2 || ! array_is_list($decoded)) {
            throw new Rejection('invalid_record_cursor', self::BAD_CURSOR);
        }

        // Podpis říká, že obsah složil {@see cursorAfter()}; tady už jen typy.
        $value = $decoded[0] ?? null;
        $id = $decoded[1] ?? null;
        if (! (is_int($value) || is_string($value) || $value === null) || ! is_string($id)) {
            throw new Rejection('invalid_record_cursor', self::BAD_CURSOR);
        }

        return [$value, $id];
    }

    /** Podpis kurzoru: obsah a otisk dotazu (druh, filtry, směr, řazení) klíčem aplikace. */
    private function signature(string $payload, string $order): string
    {
        $filters = $this->filters;
        ksort($filters);
        $query = json_encode([$this->kind, (object) $filters, $this->newestFirst, $order], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);

        return hash_hmac('sha256', "record-cursor:{$payload}:{$query}", Config::string('app.key'), true);
    }

    private static function encode(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    private static function decode(string $text): ?string
    {
        $bytes = base64_decode(strtr($text, '-_', '+/'), true);

        return $bytes === false || $bytes === '' ? null : $bytes;
    }
}
