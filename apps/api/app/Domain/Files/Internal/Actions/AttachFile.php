<?php

namespace App\Domain\Files\Internal\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Support\Database\TransactionLock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final readonly class AttachFile implements Action
{
    public function __construct(public string $messageId, public string $fileId) {}

    public function handle(ActionContext $context): array
    {
        TransactionLock::acquire('file_attachment', $context->companyId().':'.$this->messageId.':'.$this->fileId);
        $criteria = ['company_id' => $context->companyId(), 'message_id' => $this->messageId, 'file_id' => $this->fileId];
        $existing = DB::table('attachments')->where($criteria)->value('id');
        $id = is_string($existing) ? $existing : (string) Str::uuid7();
        if ($existing === null) {
            DB::table('attachments')->insert(['id' => $id, ...$criteria, 'created_at' => now(), 'updated_at' => now()]);
        }

        return ['attachment_id' => $id];
    }
}
