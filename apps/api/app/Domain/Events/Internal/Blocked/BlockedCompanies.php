<?php

namespace App\Domain\Events\Internal\Blocked;

use App\Domain\Events\BlockedWriter;
use App\Domain\Events\Internal\Position;
use Illuminate\Support\Facades\DB;
use LogicException;
use stdClass;

/** Technický stav odložených firem; obsah logu se čte jen pod RLS. */
final class BlockedCompanies
{
    /** @return list<stdClass> */
    public static function positions(?string $consumer, bool $dueOnly, int $limit, int $offset = 0): array
    {
        /** @var list<stdClass> $rows */
        $rows = DB::select('select * from event_consumer_block_positions(?, ?, ?, ?)', [$consumer, $dueOnly, $limit, $offset]);

        return $rows;
    }

    public static function find(string $consumer): ?stdClass
    {
        $row = DB::table('event_consumer_blocks')->where('consumer', $consumer)->first();

        return $row instanceof stdClass ? $row : null;
    }

    public static function position(stdClass $row): Position
    {
        if (! is_string($row->last_tx_id ?? null) || ! is_numeric($row->last_seq ?? null)) {
            throw new LogicException('Odložený kurzor nemá platnou pozici.');
        }

        return new Position($row->last_tx_id, (int) $row->last_seq);
    }

    public static function block(string $company, string $consumer, Position $from, Position $failed, int $failures): void
    {
        app(BlockedWriter::class)->block($company, $consumer, $from->txId, $from->seq, $failed->seq, $failures);
    }

    public static function advance(string $company, string $consumer, Position $position, int $nextSeq): void
    {
        app(BlockedWriter::class)->advance($company, $consumer, $position->txId, $position->seq, $nextSeq);
    }

    public static function release(string $company, string $consumer): void
    {
        app(BlockedWriter::class)->release($company, $consumer);
    }

    public static function retry(string $company, string $consumer, ?int $failedSeq = null): bool
    {
        return app(BlockedWriter::class)->retry($company, $consumer, $failedSeq);
    }
}
