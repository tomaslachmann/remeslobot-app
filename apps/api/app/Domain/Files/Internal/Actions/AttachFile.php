<?php

namespace App\Domain\Files\Internal\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\AggregateLookup;
use App\Domain\Actions\Ceiling\ConcernsCustomer;
use App\Domain\Actions\Risk\ConfirmUntilGranted\ConfirmUntilGranted;
use App\Domain\Actions\Risk\WithoutArea;
use App\Domain\Files\Events\AttachmentAdded;
use App\Domain\Files\Internal\FileRecord;
use App\Domain\Rooms\RoomCustomer;
use App\Domain\Rooms\RoomMessage;
use App\Support\Database\TransactionLock;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final readonly class AttachFile implements Action, ConcernsCustomer, ConfirmUntilGranted, WithoutArea
{
    public function __construct(public string $messageId, public string $fileId) {}

    /**
     * Zákazník místnosti zprávy, ke které se soubor přikládá.
     *
     * TODO(#325): nástroj, který parťákovi dovolí přiložit soubor, ověří přes `TurnTool::person()`,
     * že soubor patří témuž zákazníkovi jako místnost (zákazník akce je jen jeden).
     */
    public function customerId(): ?string
    {
        return RoomCustomer::ofMessage($this->messageId);
    }

    public function handle(ActionContext $context): array
    {
        if (! AggregateLookup::exists(RoomMessage::class, $this->messageId)) {
            throw (new ModelNotFoundException)->setModel(RoomMessage::class, [$this->messageId]);
        }
        if (! AggregateLookup::exists(FileRecord::class, $this->fileId)) {
            throw (new ModelNotFoundException)->setModel(FileRecord::class, [$this->fileId]);
        }
        TransactionLock::acquire('file_attachment', $context->companyId().':'.$this->messageId.':'.$this->fileId);
        $criteria = ['company_id' => $context->companyId(), 'message_id' => $this->messageId, 'file_id' => $this->fileId];
        $existing = DB::table('attachments')->where($criteria)->value('id');
        $id = is_string($existing) ? $existing : (string) Str::uuid7();
        if ($existing === null) {
            DB::table('attachments')->insert(['id' => $id, ...$criteria, 'created_at' => now(), 'updated_at' => now()]);
            $jobId = RoomMessage::query()->whereKey($this->messageId)->value('job_id');
            $context->record(AttachmentAdded::class, $id, ['message_id' => $this->messageId, 'file_id' => $this->fileId, 'job_id' => is_string($jobId) ? $jobId : null]);
        }

        return ['attachment_id' => $id];
    }
}
