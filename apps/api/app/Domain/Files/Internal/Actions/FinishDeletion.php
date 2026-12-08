<?php

namespace App\Domain\Files\Internal\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Ceiling\ConcernsNoCustomer;
use App\Domain\Actions\Risk\ConfirmUntilGranted\ConfirmUntilGranted;
use App\Domain\Actions\Risk\WithoutArea;
use App\Domain\Files\FileObjectStatus;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final readonly class FinishDeletion implements Action, ConcernsNoCustomer, ConfirmUntilGranted, WithoutArea
{
    public function __construct(public string $objectId) {}

    public function handle(ActionContext $context): array
    {
        if (DB::table('file_objects')->where('id', $this->objectId)->where('status', FileObjectStatus::Deleting->value)->delete() !== 1) {
            throw new RuntimeException('Výmaz objektu nelze dokončit.');
        }

        return [];
    }
}
