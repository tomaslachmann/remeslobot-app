<?php

namespace App\Domain\Events\Internal\Blocked;

use App\Domain\Events\Internal\Position;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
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

    public static function find(string $consumer, bool $due = false): ?stdClass
    {
        $query = DB::table('event_consumer_blocks')->where('consumer', $consumer);
        if ($due) {
            $query->where('status', 'retrying')->where('retry_at', '<=', DB::raw('now()'));
        }
        $row = $query->first();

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
        DB::select('select event_consumer_block_insert(?::uuid, ?, ?::xid8, ?, ?)', [(string) Str::uuid7(), $consumer, $from->txId, $from->seq, $failed->seq]);
    }

    public static function advance(string $company, string $consumer, Position $position, int $nextSeq): void
    {
        DB::select('select event_consumer_block_advance(?, ?::xid8, ?, ?)', [$consumer, $position->txId, $position->seq, $nextSeq]);
    }

    public static function release(string $company, string $consumer): void
    {
        DB::select('select event_consumer_block_release(?)', [$consumer]);
    }

    public static function retry(string $company, string $consumer, ?int $failedSeq = null): bool
    {
        return CompanyContext::run($company, fn () => DB::scalar('select event_consumer_block_retry(?)', [$consumer]) === true);
    }

    public static function fail(string $consumer, int $failedSeq, bool $internal): ?stdClass
    {
        $row = DB::selectOne('select * from event_consumer_block_fail(?, ?, ?)', [$consumer, $failedSeq, $internal]);

        return $row instanceof stdClass ? $row : null;
    }
}
