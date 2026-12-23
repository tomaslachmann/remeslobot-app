<?php

namespace App\Domain\Files\Internal\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Ceiling\ConcernsCustomer;
use App\Domain\Actions\Risk\ConfirmUntilGranted\ConfirmUntilGranted;
use App\Domain\Actions\Risk\WithoutArea;
use App\Domain\Files\Events\FileDeleted;
use App\Domain\Files\FileCustomer;
use App\Domain\Files\FileObjectStatus;
use App\Domain\Files\FileRejected;
use App\Domain\Files\PersonErasure\FilesErasureStep;
use App\Domain\Files\Retention\RetentionClasses;
use App\Domain\Files\Subjects\FileSubjectTypes;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** U poslední vazby ponechá trvalý záznam až do smazání fyzického objektu. */
final readonly class DeleteFile implements Action, ConcernsCustomer, ConfirmUntilGranted, WithoutArea
{
    public function __construct(public string $fileId) {}

    public function customerId(): ?string
    {
        return FileCustomer::ofFile($this->fileId);
    }

    /** @throws FileRejected */
    public function handle(ActionContext $context): array
    {
        $file = DB::table('files')->where('id', $this->fileId)->first();
        if ($file === null) {
            $deleting = DB::table('file_objects')->where('deleted_file_id', $this->fileId)->where('status', FileObjectStatus::Deleting->value)->first();
            if ($deleting === null) {
                throw new ModelNotFoundException('Soubor nebo související záznam nebyl nalezen.');
            }

            return ['object_id' => $deleting->id, 'storage_key' => $deleting->storage_key];
        }
        $retention = is_string($file->retention_class) ? app(RetentionClasses::class)->find($file->retention_class) : null;
        if ($retention === null || ! $retention->mayDelete($this->fileId)) {
            throw new FileRejected(FileRejected::RETENTION_UNDECIDED, 'Výmaz souboru není povolen retenční třídou.');
        }

        return self::remove($context, $this->fileId);
    }

    /**
     * Smaže soubor uvnitř běžící akce bez dotazu na retenční třídu: ptá se jí {@see self::handle()} a výmaz člověka
     * ({@see FilesErasureStep}). Obsah zamkne před souborem jako ostatní akce a po poslední vazbě ho pošle do výmazu.
     *
     * @return array{object_id?: string, storage_key?: string} obsah, na který už nic nevede
     *
     * @throws FileRejected
     */
    public static function remove(ActionContext $context, string $fileId): array
    {
        do {
            $objectId = DB::table('files')->where('id', $fileId)->value('object_id');
            $object = DB::table('file_objects')->where('id', $objectId)->lockForUpdate()->first();
            $file = DB::table('files')->where('id', $fileId)->lockForUpdate()->first();
            // Převod na JPEG mohl mezi čtením a zámkem obsah souboru vyměnit.
        } while ($file !== null && $file->object_id !== $objectId);
        if ($file === null) {
            return [];
        }
        if ($object === null || ! in_array($object->status, [FileObjectStatus::Pending->value, FileObjectStatus::Ready->value], true) || ! is_string($object->id) || ! is_string($object->storage_key)) {
            throw new RuntimeException('Soubor nelze smazat.');
        }
        if (DB::table('attachments')->where('file_id', $fileId)->exists()) {
            throw new FileRejected(FileRejected::FILE_ATTACHED, 'Nejprve odeber přílohy zpráv.');
        }
        DB::table('files')->where('id', $fileId)->delete();
        if ($file->announced && is_string($file->subject_type) && is_string($file->subject_id)) {
            $subject = app(FileSubjectTypes::class)->get($file->subject_type);
            $context->record(FileDeleted::class, $fileId, ['job_id' => $subject->jobId($file->subject_id)]);
        }
        if (DB::table('files')->where('object_id', $object->id)->exists()) {
            return [];
        }
        DB::table('file_objects')->where('id', $object->id)->update([
            'status' => FileObjectStatus::Deleting->value, 'deleted_file_id' => $fileId, 'recovery_attempts' => 0, 'recovery_after' => null, 'updated_at' => now(),
        ]);

        return ['object_id' => $object->id, 'storage_key' => $object->storage_key];
    }
}
