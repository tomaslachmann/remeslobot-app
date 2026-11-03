<?php

namespace App\Domain\Files\Internal\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use Illuminate\Support\Facades\DB;

/** Technický backoff, aby rozbité objekty neblokovaly novější pokusy. */
final readonly class DeferRecovery implements Action
{
    public function __construct(public string $objectId) {}

    public function handle(ActionContext $context): array
    {
        DB::table('file_objects')->where('id', $this->objectId)->update(['updated_at' => now()]);

        return [];
    }
}
