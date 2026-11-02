<?php

namespace App\Domain\Files\Internal\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Support\Database\TransactionLock;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** U poslední vazby ponechá trvalý záznam až do smazání fyzického objektu. */
final readonly class DeleteFile implements Action
{
    public function __construct(public string $fileId) {}

    public function handle(ActionContext $context): array
    {
        $file = DB::table('files')->where('id', $this->fileId)->first();
        if ($file === null) {
            $deleting = DB::table('file_objects')->where('deleted_file_id', $this->fileId)->where('status', 'deleting')->first();
            if ($deleting === null) {
                throw new RuntimeException('Soubor nebyl nalezen.');
            }

            return ['object_id' => $deleting->id, 'storage_key' => $deleting->storage_key];
        }
        $object = DB::table('file_objects')->where('id', $file->object_id)->first();
        if ($object === null || ! in_array($object->status, ['pending', 'ready'], true) || ! is_string($object->sha256)) {
            throw new RuntimeException('Soubor nelze smazat.');
        }
        TransactionLock::acquire('file_content', $context->companyId().':'.$object->sha256);
        DB::table('attachments')->where('file_id', $this->fileId)->delete();
        DB::table('files')->where('id', $this->fileId)->delete();
        if (DB::table('files')->where('object_id', $object->id)->exists()) {
            return [];
        }
        DB::table('file_objects')->where('id', $object->id)->update([
            'status' => 'deleting', 'deleted_file_id' => $this->fileId, 'updated_at' => now(),
        ]);

        return ['object_id' => $object->id, 'storage_key' => $object->storage_key];
    }
}
