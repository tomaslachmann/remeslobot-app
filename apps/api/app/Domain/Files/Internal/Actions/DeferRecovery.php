<?php

namespace App\Domain\Files\Internal\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Ceiling\ConcernsNoCustomer;
use App\Domain\Actions\Risk\ConfirmUntilGranted\ConfirmUntilGranted;
use App\Domain\Actions\Risk\WithoutArea;
use Illuminate\Support\Facades\DB;

/** Rostoucí prodleva brání opakovanému zahlcování logu chybnými objekty. */
final readonly class DeferRecovery implements Action, ConcernsNoCustomer, ConfirmUntilGranted, WithoutArea
{
    public function __construct(public string $objectId) {}

    public function handle(ActionContext $context): array
    {
        $object = DB::table('file_objects')->where('id', $this->objectId)->lockForUpdate()->first();
        if ($object !== null) {
            $attempts = min(9, (is_numeric($object->recovery_attempts) ? (int) $object->recovery_attempts : 0) + 1);
            $minutes = min(1440, 5 * 2 ** $attempts);
            DB::table('file_objects')->where('id', $this->objectId)->update([
                'recovery_attempts' => $attempts, 'recovery_after' => now()->addMinutes($minutes), 'updated_at' => now(),
            ]);
        }

        return [];
    }
}
