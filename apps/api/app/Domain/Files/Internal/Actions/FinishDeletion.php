<?php

namespace App\Domain\Files\Internal\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final readonly class FinishDeletion implements Action
{
    public function __construct(public string $objectId) {}

    public function handle(ActionContext $context): array
    {
        if (DB::table('file_objects')->where('id', $this->objectId)->where('status', 'deleting')->delete() !== 1) {
            throw new RuntimeException('Výmaz objektu nelze dokončit.');
        }

        return [];
    }
}
