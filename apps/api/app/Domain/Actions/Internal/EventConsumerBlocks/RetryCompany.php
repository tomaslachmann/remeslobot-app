<?php

namespace App\Domain\Actions\Internal\EventConsumerBlocks;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Support\Retry\Backoff;
use Illuminate\Support\Facades\DB;

/** Nové selhání odloží jen firmu; operátor může naplánovat okamžité opakování. */
final readonly class RetryCompany implements Action
{
    public function __construct(public string $consumer, public ?int $failedSeq = null) {}

    public function handle(ActionContext $context): array
    {
        if ($this->failedSeq === null) {
            $updated = DB::table('event_consumer_blocks')->where('consumer', $this->consumer)->update(['retry_at' => now(), 'updated_at' => now()]);
        } else {
            $updated = DB::update(sprintf(<<<'SQL'
                update event_consumer_blocks set failed_seq = ?, failures = case when failed_seq = ? then failures + 1 else 1 end,
                    retry_at = now() + %s, updated_at = now() where consumer = ?
                SQL, Backoff::intervalSql('case when failed_seq = ? then failures + 1 else 1 end')), [$this->failedSeq, $this->failedSeq, $this->failedSeq, $this->consumer]);
        }

        return ['updated' => $updated === 1];
    }
}
