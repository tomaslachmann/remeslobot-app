<?php

namespace App\Domain\Events\Internal;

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
    public static function of(string $consumer): Position
    {
        DB::insert('insert into event_consumers (name) values (?) on conflict (name) do nothing', [$consumer]);
        $row = DB::selectOne('select last_tx_id::text as tx_id, last_seq as seq from event_consumers where name = ?', [$consumer]);

        return self::position($row);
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

        return array_values(array_map(self::position(...), $rows));
    }

    /**
     * Posune kurzor, jen když pořád stojí tam, odkud ho posouváme. Zamkne řádek do konce
     * transakce, takže dva workery tutéž událost nezpracují.
     */
    public static function advance(string $consumer, Position $from, Position $to): bool
    {
        return DB::update(
            'update event_consumers set last_tx_id = ?::xid8, last_seq = ?, updated_at = now() where name = ? and last_tx_id = ?::xid8 and last_seq = ?',
            [$to->txId, $to->seq, $consumer, $from->txId, $from->seq],
        ) === 1;
    }

    private static function position(mixed $row): Position
    {
        $row = $row instanceof stdClass ? $row : new stdClass;

        return new Position(
            is_string($row->tx_id ?? null) ? $row->tx_id : '0',
            is_numeric($row->seq ?? null) ? (int) $row->seq : 0,
            is_string($row->company_id ?? null) ? $row->company_id : null,
        );
    }
}
