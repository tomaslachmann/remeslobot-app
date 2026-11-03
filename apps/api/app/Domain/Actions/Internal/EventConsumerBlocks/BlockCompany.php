<?php

namespace App\Domain\Actions\Internal\EventConsumerBlocks;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Support\Retry\Backoff;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Zapíše první odloženou pozici; globální kurzor postupuje ve stejné transakci. */
final readonly class BlockCompany implements Action
{
    public function __construct(public string $consumer, public string $beforeTx, public int $beforeSeq, public int $failedSeq, public int $failures) {}

    public function handle(ActionContext $context): array
    {
        DB::insert(sprintf(<<<'SQL'
            insert into event_consumer_blocks (id, company_id, consumer, last_tx_id, last_seq, failed_seq, failures, retry_at, created_at, updated_at)
            values (?, ?, ?, ?::xid8, ?, ?, ?, now() + %s, now(), now())
            SQL, Backoff::intervalSql('?')), [(string) Str::uuid7(), $context->companyId(), $this->consumer,
            $this->beforeTx, $this->beforeSeq, $this->failedSeq, $this->failures, $this->failures]);

        return [];
    }
}
