<?php

namespace App\Domain\Events\Internal;

use App\Domain\Events\StartFrom;
use Illuminate\Support\Facades\DB;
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
    /** Nejdelší odklad po opakovaném selhání (sekundy). */
    private const int MAX_BACKOFF = 900;

    /** Exponent, od kterého je odklad vždy nejdelší (2^10 s > 900 s); dál by `power` jen přetékal. */
    private const int MAX_EXPONENT = 10;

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
     * exponenciálně (1 s, 2 s, 4 s… nejvýš 15 min).
     *
     * @return int kolikrát po sobě konzument na této události selhal
     */
    public static function fail(string $consumer, Position $at): int
    {
        $row = DB::selectOne(<<<'SQL'
            update event_consumers c
            set failed_seq = ?, failures = n.failures, updated_at = now(),
                retry_at = now() + least(power(2, least(n.failures - 1, ?)), ?) * interval '1 second'
            from (select case when failed_seq = ? then failures + 1 else 1 end as failures from event_consumers where name = ?) n
            where c.name = ?
            returning c.failures
            SQL, [$at->seq, self::MAX_EXPONENT, self::MAX_BACKOFF, $at->seq, $consumer, $consumer]);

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
