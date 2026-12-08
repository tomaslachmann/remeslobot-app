<?php

namespace App\Domain\Files\Internal\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Ceiling\ConcernsNoCustomer;
use App\Domain\Actions\Risk\ConfirmUntilGranted\ConfirmUntilGranted;
use App\Domain\Actions\Risk\WithoutArea;
use App\Domain\Files\FileObjectStatus;
use Illuminate\Support\Facades\DB;

/** Osiřelý neohlášený záznam bez objektu a příloh lze po lhůtě odstranit. */
final readonly class ExpirePending implements Action, ConcernsNoCustomer, ConfirmUntilGranted, WithoutArea
{
    public function __construct(public string $objectId) {}

    public function handle(ActionContext $context): array
    {
        $object = DB::table('file_objects')->where('id', $this->objectId)->where('status', FileObjectStatus::Pending->value)->where('created_at', '<=', now()->subDay())->lockForUpdate()->first();
        if ($object === null || DB::table('files')->where('object_id', $this->objectId)->where('announced', true)->exists()
            || DB::table('attachments')->join('files', 'files.id', '=', 'attachments.file_id')->where('files.object_id', $this->objectId)->exists()) {
            return ['expired' => false];
        }
        DB::table('files')->where('object_id', $this->objectId)->delete();
        DB::table('file_objects')->where('id', $this->objectId)->delete();

        return ['expired' => true];
    }
}
