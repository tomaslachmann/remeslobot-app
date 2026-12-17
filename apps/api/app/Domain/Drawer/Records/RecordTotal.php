<?php

namespace App\Domain\Drawer\Records;

use App\Domain\Actions\Rejection;
use App\Domain\Documents\Totals\SpokenAmount;
use JsonException;

/**
 * Součet záznamů (CONTEXT: Součet záznamů, #922): kolik dává míra druhu nad záznamy, které
 * odpovídají filtrům, a kolik těch záznamů je. Počítá ho jen {@see RecordKinds::total()}.
 *
 * {@see id()} je dotaz, ze kterého součet vznikl (druh, míra, filtry), ne jeho hodnota: kdo
 * součet později cituje, pošle jen `total_id` a registr ho týmž dotazem spočítá znovu
 * ({@see RecordKinds::totalById()}). Číslo tak nikdy nejde přes text modelu. Bez podpisu: z ID
 * vznikne zase jen dotaz ověřený proti druhu a spočítaný kódem za toho, kdo se ptá.
 */
final readonly class RecordTotal
{
    private const string BAD_ID = 'Součet s tímhle total_id neexistuje, nic se nespočítalo. Pošli total_id tak, jak přišel se součtem.';

    /**
     * @param  array<string, mixed>  $filters  filtry dotazu, ověřené proti schématu druhu
     * @param  int  $value  součet v haléřích
     * @param  int  $count  kolik záznamů se sečetlo
     * @param  list<string>  $notes  co do součtu nevstoupilo ({@see Measure::notes()}), věty pro model
     */
    public function __construct(
        public string $kind,
        public string $measure,
        public array $filters,
        public int $value,
        public string $currency,
        public int $count,
        public array $notes = [],
    ) {}

    /** Stejný dotaz má vždy stejné ID, ať filtry přišly v jakémkoli pořadí. */
    public function id(): string
    {
        $filters = $this->filters;
        ksort($filters);

        return base64_encode(json_encode([$this->kind, $this->measure, (object) $filters], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    /**
     * Dotaz, ze kterého součet s tímhle ID vznikl. Druh, míru ani filtry neověřuje, to udělá registr.
     *
     * @return array{kind: string, measure: string, filters: array<string, mixed>}
     *
     * @throws Rejection ID není z {@see id()}
     */
    public static function parse(string $id): array
    {
        $json = base64_decode($id, true);

        try {
            $query = $json === false ? null : json_decode($json, true, 4, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $query = null;
        }
        if (! is_array($query) || ! array_is_list($query) || count($query) !== 3) {
            throw new Rejection('invalid_total_id', self::BAD_ID);
        }
        [$kind, $measure, $given] = $query;

        if (! is_string($kind) || ! is_string($measure) || ! is_array($given)) {
            throw new Rejection('invalid_total_id', self::BAD_ID);
        }
        $filters = [];
        foreach ($given as $field => $value) {
            // Pole filtru má jméno; seznam místo objektu z {@see id()} není.
            if (! is_string($field)) {
                throw new Rejection('invalid_total_id', self::BAD_ID);
            }
            $filters[$field] = $value;
        }

        return ['kind' => $kind, 'measure' => $measure, 'filters' => $filters];
    }

    /**
     * Součet pro model: částka jen ve tvaru k vyslovení ({@see phrase()}), holé haléře ne (#2059, #2069); `value` nese
     * jen kód. Poznámky nese jen součet, který je má, ať výsledek pro model zůstane krátký.
     *
     * @return array{total_id: string, phrase: string, currency: string, count: int, notes?: list<string>}
     */
    public function toArray(): array
    {
        return [
            'total_id' => $this->id(), 'phrase' => $this->phrase(), 'currency' => $this->currency, 'count' => $this->count,
            ...($this->notes === [] ? [] : ['notes' => $this->notes]),
        ];
    }

    /** Částka tak, jak ji čte člověk ({@see SpokenAmount}): „8 470 Kč“. */
    public function phrase(): string
    {
        return SpokenAmount::of($this->value, $this->currency);
    }

    /**
     * Součet tak, jak ho dostane kontrola věty: částka, jak ji řekne kód, a dotaz, ze kterého vznikl,
     * aby kontrola poznala, jestli slova u částky sedí.
     *
     * @return array{phrase: string, kind: string, measure: string, filters: array<string, mixed>, count: int}
     */
    public function cited(): array
    {
        return ['phrase' => $this->phrase(), 'kind' => $this->kind, 'measure' => $this->measure, 'filters' => $this->filters, 'count' => $this->count];
    }
}
