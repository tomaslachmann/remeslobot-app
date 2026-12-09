<?php

namespace App\Domain\Events\Internal;

use App\Domain\Events\StartFrom;
use App\Support\Retry\Backoff;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use stdClass;

/**
 * Kurzor konzumenta v `event_consumers` a čtení logu za ním (ADR 0038).
 *
 * `seq` se přiděluje při zápisu, ale commituje mimo pořadí, takže čtení podle samotného `seq`
 * by přeskočilo událost pomalejší transakce. Konzumenti proto čtou v pořadí (transakce zápisu,
 * `seq`) a jen události transakcí pod hranicí nejstarší rozpracované (`pg_snapshot_xmin`):
 * ty jsou všechny dokončené a žádná další s menší transakcí už nepřibude.
 */
final class Cursor
{
    /**
     * Kde konzument stojí; `null`, když po selhání ještě čeká na další pokus. Nový kurzor
     * založí podle `$start`.
     */
    public static function due(string $consumer, StartFrom $start): ?Position
    {
        DB::insert(
            sprintf('insert into event_consumers (name, last_tx_id, last_seq) values (?, %s, 0) on conflict (name) do nothing', self::initialTxId($start)),
            [$consumer],
        );
        $row = DB::selectOne(
            'select last_tx_id::text as tx_id, last_seq as seq from event_consumers where name = ? and (retry_at is null or retry_at <= now())',
            [$consumer],
        );

        return $row instanceof stdClass ? self::position($row) : null;
    }

    /** Aktuální globální kurzor i během odkladu. */
    public static function current(string $consumer): ?Position
    {
        $row = DB::selectOne('select last_tx_id::text as tx_id, last_seq as seq from event_consumers where name = ?', [$consumer]);

        return $row instanceof stdClass ? self::position($row) : null;
    }

    /** Staré kurzory z logické obnovy se nesmí použít ani k předčasnému uvolnění firmy. */
    public static function assertSameCluster(Position $after, Position $through): void
    {
        if (DB::scalar('select ?::xid8 > pg_snapshot_xmax(pg_current_snapshot()) or ?::xid8 > pg_snapshot_xmax(pg_current_snapshot())', [$after->txId, $through->txId]) === true) {
            throw new RuntimeException('Kurzor je z jiného clusteru (cursor from another cluster), viz README.');
        }
    }

    /** První odložená událost firmy nejvýše po již zpracovaný globální kurzor (pod RLS). */
    public static function companyPending(Position $after, Position $through): ?Position
    {
        $row = DB::selectOne(
            'select tx_id::text as tx_id, seq, company_id from domain_events where (tx_id, seq) > (?::xid8, ?) and (tx_id, seq) <= (?::xid8, ?) order by tx_id, seq limit 1',
            [$after->txId, $after->seq, $through->txId, $through->seq],
        );

        return $row instanceof stdClass ? self::position($row) : null;
    }

    /**
     * Další události za kurzorem napříč firmami. Vrací jen místo a firmu, obsah se čte až
     * v kontextu firmy pod RLS (funkce `domain_event_positions`).
     *
     * @return list<Position>
     */
    public static function pending(Position $after, int $limit): array
    {
        $rows = DB::select(
            'select tx_id::text as tx_id, seq, company_id from domain_event_positions(?::xid8, ?, ?)',
            [$after->txId, $after->seq, $limit],
        );

        return array_values(array_map(fn (mixed $row) => self::position($row instanceof stdClass ? $row : new stdClass), $rows));
    }

    /** Hranice čtení teď (viz popis třídy): transakce pod ní jsou všechny dokončené. */
    public static function boundary(): string
    {
        $boundary = DB::scalar('select pg_snapshot_xmin(pg_current_snapshot())::text');

        return is_string($boundary) ? $boundary : '0';
    }

    /**
     * Události pod hranicí {@see self::boundary()} v pořadí čtení: jen pozice a agregát. Čte pod RLS
     * v kontextu firmy; pole payloadu i typy jsou v kódu volajících, ne ze vstupu. Událost vyhovuje, když
     * vyhovuje aspoň jednomu výběru (typ a přesná shoda polí payloadu).
     *
     * @param  non-empty-list<array{type: string, payload: array<string, string>}>  $selectors
     * @param  list<string>  $aggregateIds
     * @return list<array{aggregate_id: string, position: string}>
     */
    public static function settled(array $selectors, array $aggregateIds, Position $after, string $boundary, int $limit): array
    {
        $choices = [];
        $values = [];
        foreach ($selectors as $selector) {
            $choices[] = '(type = ?'.implode('', array_map(fn (string $field) => sprintf(" and payload->>'%s' = ?", $field), array_keys($selector['payload']))).')';
            array_push($values, $selector['type'], ...array_values($selector['payload']));
        }
        $rows = DB::select(
            sprintf(
                "select aggregate_id, tx_id::text || ':' || seq::text as position
                 from domain_events
                 where (%s) and aggregate_id = any(?::uuid[])
                   and (tx_id, seq) > (?::xid8, ?::bigint)
                   and tx_id < ?::xid8
                 order by tx_id, seq limit ?",
                implode(' or ', $choices),
            ),
            [...$values, '{'.implode(',', $aggregateIds).'}', $after->txId, $after->seq, $boundary, $limit],
        );

        /** @var list<array{aggregate_id: string, position: string}> */
        return array_values(array_map(fn (mixed $row): array => (array) ($row instanceof stdClass ? $row : new stdClass), $rows));
    }

    /**
     * Na začátku transakce události: zámek konzumenta do konce transakce (bez přidělení ID
     * transakce, takže nedrží hranici čtení ostatním) a kontrola, že kurzor pořád stojí tam,
     * odkud ho posouváme. Když ho drží jiný worker nebo už kurzor posunul, vrátí false.
     */
    public static function claim(string $consumer, Position $from): bool
    {
        return DB::scalar(
            'select pg_try_advisory_xact_lock(hashtextextended(?, 0)) and exists (select 1 from event_consumers where name = ? and last_tx_id = ?::xid8 and last_seq = ?)',
            ['event_consumer:'.$consumer, $consumer, $from->txId, $from->seq],
        ) === true;
    }

    /** Při zápisu selhání vyčká na jiného workera a poté znovu ověří stav firmy. */
    public static function lock(string $consumer): void
    {
        DB::select('select pg_advisory_xact_lock(hashtextextended(?, 0))', ['event_consumer:'.$consumer]);
    }

    /**
     * Na konci transakce události posune kurzor, jen když pořád stojí na `$from`, a smaže
     * záznam o selhání.
     */
    public static function advance(string $consumer, Position $from, Position $to): bool
    {
        return DB::update(
            'update event_consumers set last_tx_id = ?::xid8, last_seq = ?, failed_seq = null, failures = 0, retry_at = null, updated_at = now()
             where name = ? and last_tx_id = ?::xid8 and last_seq = ?',
            [$to->txId, $to->seq, $consumer, $from->txId, $from->seq],
        ) === 1;
    }

    /**
     * Zapíše selhání na události mimo její (vrácenou) transakci a odloží další pokus
     * exponenciálně ({@see Backoff}).
     *
     * @return int kolikrát po sobě konzument na této události selhal
     */
    public static function fail(string $consumer, Position $at): int
    {
        $row = DB::selectOne(sprintf(<<<'SQL'
            update event_consumers c
            set failed_seq = ?, failures = n.failures, updated_at = now(), retry_at = now() + %s
            from (select %s as failures from event_consumers where name = ?) n
            where c.name = ?
            returning c.failures
            SQL, Backoff::intervalSql('n.failures'), Backoff::failuresSql('failed_seq', '?', 'failures')), [$at->seq, $at->seq, $consumer, $consumer]);

        return $row instanceof stdClass && is_int($row->failures) ? $row->failures : 1;
    }

    /**
     * Transakce počátečního kurzoru jako výraz SQL (`seq` je vždy 0).
     */
    private static function initialTxId(StartFrom $start): string
    {
        return match ($start) {
            StartFrom::Beginning => "'0'::xid8",
            StartFrom::Now => 'pg_snapshot_xmin(pg_current_snapshot())',
        };
    }

    private static function position(stdClass $row): Position
    {
        return new Position(
            is_string($row->tx_id ?? null) ? $row->tx_id : '0',
            is_numeric($row->seq ?? null) ? (int) $row->seq : 0,
            is_string($row->company_id ?? null) ? $row->company_id : null,
        );
    }
}
