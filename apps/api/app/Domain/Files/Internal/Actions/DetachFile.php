<?php

namespace App\Domain\Files\Internal\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Ceiling\ConcernsCustomer;
use App\Domain\Actions\Risk\ConfirmUntilGranted\ConfirmUntilGranted;
use App\Domain\Actions\Risk\WithoutArea;
use App\Domain\Files\Events\AttachmentRemoved;
use App\Domain\Files\FileCustomer;
use App\Domain\Rooms\RoomMessage;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final readonly class DetachFile implements Action, ConcernsCustomer, ConfirmUntilGranted, WithoutArea
{
    public function __construct(public string $attachmentId) {}

    public function customerId(): ?string
    {
        return FileCustomer::ofAttachment($this->attachmentId);
    }

    public function handle(ActionContext $context): array
    {
        if (! Str::isUuid($this->attachmentId)) {
            throw new ModelNotFoundException('Soubor nebo související záznam nebyl nalezen.');
        }
        $row = DB::table('attachments')->where('id', $this->attachmentId)->lockForUpdate()->first();
        if ($row === null || ! is_string($row->message_id) || ! is_string($row->file_id)) {
            throw new ModelNotFoundException('Soubor nebo související záznam nebyl nalezen.');
        }
        $jobId = RoomMessage::query()->whereKey($row->message_id)->value('job_id');
        DB::table('attachments')->where('id', $this->attachmentId)->delete();
        $context->record(AttachmentRemoved::class, $this->attachmentId, [
            'message_id' => $row->message_id, 'file_id' => $row->file_id, 'job_id' => is_string($jobId) ? $jobId : null,
        ]);

        return [];
    }
}
