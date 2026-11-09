<?php

namespace App\Domain\Drawer\Records;

use App\Domain\Actions\Rejection;
use App\Domain\Ai\SchemaValidator;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use JsonException;
use LogicException;

/**
 * Dotaz výpisu záznamů jednoho druhu: filtry, řazení, limit a kurzor. Vzniká jen přes
 * {@see of()}, takže filtry vždy odpovídají schématu druhu. Stránkování je v {@see page()}:
 * druh dotaz zúží podle filtrů a řazení, limit a kurzor nechá na něm.
 */
final readonly class RecordQuery
{
    public const int DEFAULT_LIMIT = 20;

    public const int MAX_LIMIT = 50;

    /**
     * @param  array<string, mixed>  $filters
     */
    private function __construct(
        public array $filters,
        public bool $newestFirst,
        public int $limit,
        public ?string $cursor,
    ) {}

    /**
     * Dotaz ověřený proti filtrům druhu stejným validátorem jako vstup nástrojů
     * ({@see SchemaValidator}). Limit se drží v mezích 1 až {@see MAX_LIMIT}.
     *
     * @param  array<string, mixed>  $filters
     *
     * @throws Rejection filtr mimo schéma druhu; text říká povolená pole
     */
    public static function of(RecordKind $kind, array $filters = [], bool $newestFirst = true, int $limit = self::DEFAULT_LIMIT, ?string $cursor = null): self
    {
        $schema = $kind->filters();
        $violations = SchemaValidator::violations($schema->toJson(), json_encode((object) $filters, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));

        if ($violations !== []) {
            $fields = $schema->fields() === [] ? 'žádná' : implode(', ', $schema->fields());

            throw new Rejection(
                'invalid_record_filter',
                "Druh záznamu {$kind->name()} takhle filtrovat nejde, nic se nenačetlo. Povolená pole: {$fields}. ".implode('; ', $violations),
                ['kind' => $kind->name(), 'fields' => $schema->fields()],
            );
        }

        return new self($filters, $newestFirst, max(1, min($limit, self::MAX_LIMIT)), $cursor);
    }

    /** Hodnota filtru, `null` když ho dotaz nemá. */
    public function filter(string $field): mixed
    {
        return $this->filters[$field] ?? null;
    }

    /**
     * Stránka dotazu: řadí podle `$column` a při shodě podle klíče, takže pořadí je vždy stejné
     * a stránky se nepřekrývají ani nic nevynechají. Počet je za celý dotaz bez kurzoru.
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query  dotaz druhu už zúžený o filtry a `excluded()`, bez vlastního řazení
     * @param  string  $column  sloupec řazení podle kódu druhu, bez názvu tabulky a nikdy `null` (`created_at`)
     * @param  Closure(TModel): RecordRow  $row
     *
     * @throws Rejection kurzor není z předchozí stránky
     */
    public function page(Builder $query, string $column, Closure $row): RecordPage
    {
        $count = (clone $query)->count();
        $key = $query->getModel()->getKeyName();
        [$direction, $operator] = $this->newestFirst ? ['desc', '<'] : ['asc', '>'];

        if ($this->cursor !== null) {
            [$value, $id] = self::decode($this->cursor);
            $query->where(fn (Builder $after) => $after->where($column, $operator, $value)
                ->orWhere(fn (Builder $tie) => $tie->where($column, $value)->where($key, $operator, $id)));
        }

        $models = $query->orderBy($column, $direction)->orderBy($key, $direction)->limit($this->limit + 1)->get();
        $shown = $models->take($this->limit);
        $last = $models->count() > $this->limit ? $shown->last() : null;

        return new RecordPage(array_values($shown->map($row)->all()), $count, $last === null ? null : self::encode($last, $column));
    }

    /** Kurzor za řádkem: hodnota sloupce řazení, jak ji vrátila databáze, a klíč. */
    private static function encode(Model $last, string $column): string
    {
        $value = $last->getRawOriginal($column);
        $id = $last->getKey();

        if (! is_string($value) || ! is_string($id)) {
            throw new LogicException("Stránkovat jde jen podle sloupce bez null a textového klíče, ne podle {$column}.");
        }

        return rtrim(strtr(base64_encode(json_encode([$value, $id], JSON_THROW_ON_ERROR)), '+/', '-_'), '=');
    }

    /**
     * @return array{string, string}
     *
     * @throws Rejection
     */
    private static function decode(string $cursor): array
    {
        try {
            $decoded = json_decode((string) base64_decode(strtr($cursor, '-_', '+/'), true), true, 4, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $decoded = null;
        }

        if (! is_array($decoded) || count($decoded) !== 2 || ! is_string($decoded[0] ?? null) || ! is_string($decoded[1] ?? null)) {
            throw new Rejection('invalid_record_cursor', 'Kurzor není z předchozí stránky, nic se nenačetlo. Pošli next_cursor tak, jak přišel, nebo začni bez něj.');
        }

        return [$decoded[0], $decoded[1]];
    }
}
