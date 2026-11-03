<?php

namespace App\Domain\Actions\Internal\EventConsumerBlocks;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use Illuminate\Support\Facades\DB;

/** Posun záznamu je ve stejné transakci jako účinek konzumenta. */
final readonly class AdvanceCompany implements Action
{
    public function __construct(public string $consumer, public string $txId, public int $seq, public int $nextSeq) {}

    public function handle(ActionContext $context): array
    {
        DB::table('event_consumer_blocks')->where('consumer', $this->consumer)->update([
            'last_tx_id' => $this->txId, 'last_seq' => $this->seq,
            'failed_seq' => $this->nextSeq, 'failures' => 0, 'retry_at' => now(), 'updated_at' => now(),
        ]);

        return [];
    }
}
