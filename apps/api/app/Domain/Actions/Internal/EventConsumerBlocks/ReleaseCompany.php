<?php

namespace App\Domain\Actions\Internal\EventConsumerBlocks;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use Illuminate\Support\Facades\DB;

final readonly class ReleaseCompany implements Action
{
    public function __construct(public string $consumer) {}

    public function handle(ActionContext $context): array
    {
        DB::table('event_consumer_blocks')->where('consumer', $this->consumer)->delete();

        return [];
    }
}
