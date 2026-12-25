<?php

namespace App\Domain\Events;

use App\Domain\Events\Internal\Cursor;
use App\Domain\Events\Internal\Position;
use App\Support\Database\Jsonb;
use App\Support\Tenancy\CompanyContext;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;
use stdClass;

/**
 * Log doménových událostí firmy a zároveň transakční outbox (ADR 0035, 0038).
 *
 * Událost se zapíše v transakci volajícího, takže vznikne, jen když se commitne i změna
 * stavu. Zapisuje jen `Actions::run` (RLS pustí zápis jen s jeho příznakem); měnit ani mazat
 * události aplikace nesmí. Čas, den firmy a transakci zápisu doplní databáze.
 */
final class EventLog
{
    private const string TABLE = 'domain_events';

    /** Kanál, kterým databáze po commitu zápisu probudí konzumenty (#357, trigger `notify_insert`). */
    public const string CHANNEL = self::TABLE;

    public function __construct(private readonly EventTypes $types) {}

    /**
     * Hranice čtení teď: každá transakce pod ní už skončila, takže její události vidí každé pozdější čtení; událost
     * s `tx_id` od hranice výš čtení vidět nemuselo. `seq` k tomu nestačí, commituje se mimo pořadí ({@see Cursor}).
     */
    public function boundary(): string
    {
        return Cursor::boundary();
    }

    /**
     * @param  class-string<EventType>  $type
     * @param  array<string, mixed>  $payload
     * @return string ID události
     */
    public function append(EventCause $cause, string $type, string $aggregateId, array $payload = []): string
    {
        $eventType = $this->types->get($type);
        $this->types->assertPayload($eventType, $payload);
        $json = Jsonb::encode((object) $payload);
        $id = (string) Str::uuid7();

        $row = [
            'id' => $id,
            'company_id' => $cause->companyId,
            'type' => $eventType->name(),
            'schema_version' => $eventType->version(),
            'aggregate_type' => $eventType->aggregate(),
            'aggregate_id' => $aggregateId,
            'actor_kind' => $cause->actorKind,
            'actor_id' => $cause->actorId,
            'causation_id' => $cause->invocationId,
            'direct' => $cause->direct,
            'payload' => $json,
        ];

        DB::table(self::TABLE)->insert([...$row, ...$this->links($eventType, $aggregateId, $payload, $row)]);

        return $id;
    }

    /**
     * Typované vazby, které deklaruje typ události ({@see LinksAggregates}); log je jen zapíše.
     *
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $row
     * @return array<string, string|null>
     */
    private function links(EventType $type, string $aggregateId, array $payload, array $row): array
    {
        $links = $type instanceof LinksAggregates ? $type->links($aggregateId, $payload) : [];

        if (($clash = array_intersect_key($links, $row)) !== []) {
            throw new LogicException(sprintf('Vazba události %s nesmí přepsat sloupec logu: %s.', $type->name(), implode(', ', array_keys($clash))));
        }

        return $links;
    }

    /**
     * Čtení pro okrajové čtenáře (třeba výlohu): kde v logu jsou události typu `$type` agregátů
     * za pozicí `$after` (`tx:seq`, `0:0` = od začátku), ve stejném pravidle jako konzumenti
     * (ADR 0038), takže později commitnutá starší událost se nepřeskočí.
     *
     * Hranici zjistí log dřív, než zavolá `$aggregateIds`: co je pod ní, je commitnuté, a čtenář
     * to tedy ve své tabulce uvidí. Jeden seznam a jeden dotaz by to s různým snímkem nezaručily.
     * Vrací ID agregátu a pozici, obsah si čtenář čte ze své tabulky.
     *
     * @param  class-string<EventType>  $type
     * @param  Closure(): list<string>  $aggregateIds
     * @param  array<string, string>  $payload  přesná shoda polí payloadu
     * @return list<array{aggregate_id: string, position: string}>
     */
    public function settledAfter(string $type, Closure $aggregateIds, array $payload, string $after, int $limit): array
    {
        return $this->settledAfterAny([['type' => $type, 'payload' => $payload]], $aggregateIds, $after, $limit);
    }

    /**
     * Jako {@see self::settledAfter()}, ale ve společném pořadí a s jednou hranicí pro víc druhů událostí: událost
     * vyhovuje, když vyhovuje aspoň jednomu výběru. Jeden kurzor tak platí pro všechny druhy a žádná událost se
     * mezi druhy nepřeskočí.
     *
     * @param  non-empty-list<array{type: class-string<EventType>, payload: array<string, string>}>  $selectors
     * @param  Closure(): list<string>  $aggregateIds
     * @return list<array{aggregate_id: string, position: string}>
     */
    public function settledAfterAny(array $selectors, Closure $aggregateIds, string $after, int $limit): array
    {
        CompanyContext::active();
        $boundary = Cursor::boundary();
        $ids = $aggregateIds();
        if ($ids === []) {
            return [];
        }
        [$txId, $seq] = explode(':', $after, 2);

        return Cursor::settled(
            array_map(fn (array $selector): array => ['type' => $this->types->get($selector['type'])->name(), 'payload' => $selector['payload']], $selectors),
            $ids, new Position($txId, (int) $seq), $boundary, $limit,
        );
    }

    /**
     * Událost firmy z `CompanyContext::run()` podle pořadí v logu.
     */
    public function find(int $seq): StoredEvent
    {
        CompanyContext::active();
        $row = DB::table(self::TABLE)->where('seq', $seq)->first();

        return $row instanceof stdClass
            ? StoredEvent::fromRow($row, $this->types)
            : throw new LogicException("Událost {$seq} v logu firmy není.");
    }

    /**
     * Událost firmy z `CompanyContext::run()` podle ID, nebo `null`, když v logu není (podnět nese ID události
     * jako zdroj, test nebo starý zdroj ho nemusí mít).
     */
    public function findById(string $id): ?StoredEvent
    {
        CompanyContext::active();
        $row = Str::isUuid($id) ? DB::table(self::TABLE)->where('id', $id)->first() : null;

        return $row instanceof stdClass ? StoredEvent::fromRow($row, $this->types) : null;
    }

    /**
     * Jako {@see self::findById()}, víc událostí jedním dotazem. Událost, která v logu není, ve výsledku chybí.
     *
     * @param  list<string>  $ids
     * @return array<string, StoredEvent> podle ID události
     */
    public function findByIds(array $ids): array
    {
        CompanyContext::active();
        $rows = $ids === [] ? [] : DB::table(self::TABLE)->whereIn('id', array_filter($ids, Str::isUuid(...)))->get()->all();
        $events = [];
        foreach ($rows as $row) {
            $event = StoredEvent::fromRow($row, $this->types);
            $events[$event->id] = $event;
        }

        return $events;
    }

    /**
     * Poslední událost typu `$type` nad agregátem `$aggregateId` ve firmě z `CompanyContext::run()`,
     * nebo `null`, když v logu není.
     *
     * @param  class-string<EventType>  $type
     */
    public function latest(string $type, string $aggregateId): ?StoredEvent
    {
        return $this->latestOf($type, [$aggregateId])[$aggregateId] ?? null;
    }

    /**
     * Poslední událost typu `$type` nad každým z agregátů `$aggregateIds` jedním dotazem, ve firmě
     * z `CompanyContext::run()`. Agregát bez takové události ve výsledku není.
     *
     * @param  class-string<EventType>  $type
     * @param  list<string>  $aggregateIds
     * @return array<string, StoredEvent> podle ID agregátu
     */
    public function latestOf(string $type, array $aggregateIds): array
    {
        CompanyContext::active();
        if ($aggregateIds === []) {
            return [];
        }
        $rows = DB::table(self::TABLE)->selectRaw('distinct on (aggregate_id) *')
            ->where('type', $this->types->get($type)->name())->whereIn('aggregate_id', $aggregateIds)
            ->orderBy('aggregate_id')->orderByDesc('seq')->get();
        $events = [];

        foreach ($rows as $row) {
            $event = StoredEvent::fromRow($row, $this->types);
            $events[$event->aggregateId] = $event;
        }

        return $events;
    }

    /**
     * Události typu `$type` ve firmě z `CompanyContext::run()`, od nejstarší (nejvýš `$limit`), jejichž textová pole
     * payloadu mají všechna hodnoty z `$payload` (shoda `payload->>'pole' = hodnota`, aby dotaz seděl na částečné indexy
     * nad výrazem, např. `domain_events_message_sent`), a je-li zadán `$aggregateId`, jen nad tímto agregátem. Čtení pro
     * příběh dokladu (#1511): co se s dokladem stalo, i když událost nese doklad jen v payloadu.
     *
     * @param  class-string<EventType>  $type
     * @param  array<string, string>  $payload
     * @return list<StoredEvent>
     */
    public function matching(string $type, array $payload = [], ?string $aggregateId = null, ?int $limit = null): array
    {
        CompanyContext::active();
        $query = DB::table(self::TABLE)->where('type', $this->types->get($type)->name());
        foreach ($payload as $field => $value) {
            // Název pole je kód volajícího, ne vstup: do výrazu se vkládá, aby seděl na index.
            preg_match('/^[a-z_]+$/', $field) === 1 || throw new InvalidArgumentException("Neplatné pole payloadu {$field}.");
            $query->whereRaw("payload->>'{$field}' = ?", [$value]); // @phpstan-ignore argument.type (pole je ověřený identifikátor z kódu)
        }
        if ($aggregateId !== null) {
            $query->where('aggregate_id', $aggregateId);
        }
        if ($limit !== null) {
            $query->limit($limit);
        }

        return array_values(array_map(fn (stdClass $row) => StoredEvent::fromRow($row, $this->types), $query->orderBy('seq')->get()->all()));
    }

    /**
     * Nejvýš `$limit` posledních událostí agregátů druhu `$aggregateType` na časové ose zakázek `$jobIds` od `$since`,
     * od nejstarší, ve firmě z `CompanyContext::run()` (vazba `job_id`, {@see LinksAggregates}). Čtení pro složku
     * myšlení: co se se záznamy zakázky stalo (#231).
     *
     * @param  list<string>  $jobIds
     * @return list<StoredEvent>
     */
    public function ofJobs(string $aggregateType, array $jobIds, CarbonImmutable $since, int $limit): array
    {
        CompanyContext::active();
        if ($jobIds === []) {
            return [];
        }
        $rows = DB::table(self::TABLE)->where('aggregate_type', $aggregateType)->whereIn('job_id', $jobIds)
            ->where('occurred_at', '>=', $since)->orderByDesc('seq')->limit($limit)->get();

        return array_values(array_reverse(array_map(fn (stdClass $row) => StoredEvent::fromRow($row, $this->types), $rows->all())));
    }
}
