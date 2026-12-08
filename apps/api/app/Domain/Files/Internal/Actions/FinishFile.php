<?php

namespace App\Domain\Files\Internal\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Ceiling\ConcernsCustomer;
use App\Domain\Actions\Risk\ConfirmUntilGranted\ConfirmUntilGranted;
use App\Domain\Actions\Risk\WithoutArea;
use App\Domain\Files\Events\FileStored;
use App\Domain\Files\FileCustomer;
use App\Domain\Files\FileObjectStatus;
use App\Domain\Files\Origin;
use App\Domain\Files\ScanStatus;
use App\Domain\Files\Subjects\FileSubjectTypes;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use LogicException;

final readonly class FinishFile implements Action, ConcernsCustomer, ConfirmUntilGranted, WithoutArea
{
    public function __construct(public string $objectId, public string $fileId) {}

    public function customerId(): ?string
    {
        return FileCustomer::ofFile($this->fileId);
    }

    public function handle(ActionContext $context): array
    {
        // Stejné pořadí zámků jako RecordScan: objekt před jeho vazbami.
        $object = DB::table('file_objects')->where('id', $this->objectId)->lockForUpdate()->first();
        $file = DB::table('files')->where('id', $this->fileId)->where('object_id', $this->objectId)->lockForUpdate()->first();
        if ($file === null) {
            throw new ModelNotFoundException('Soubor nebo související záznam nebyl nalezen.');
        }
        $updated = DB::table('file_objects')->where('id', $this->objectId)->whereIn('status', [FileObjectStatus::Pending->value, FileObjectStatus::Ready->value])
            ->update(['status' => FileObjectStatus::Ready->value, 'recovery_attempts' => 0, 'recovery_after' => null, 'updated_at' => now()]);
        if ($object === null || $updated !== 1 || ! is_string($file->subject_type) || ! is_string($file->subject_id)) {
            throw new LogicException('Rozpracovaný soubor nelze dokončit.');
        }
        $newlyAnnounced = ! $file->announced;
        if ($newlyAnnounced) {
            DB::table('files')->where('id', $this->fileId)->update(['announced' => true, 'updated_at' => now()]);
            $subject = app(FileSubjectTypes::class)->get($file->subject_type);
            $context->record(FileStored::class, $this->fileId, ['job_id' => $subject->jobId($file->subject_id)]);
            // Nová vazba na už zkontrolovaný obsah dostane výsledek hned (i zavirovaný, #160).
            // Systémový obsah se nekontroluje, je čistý od vzniku (#146): „zkontrolováno“ by lhalo.
            $status = ScanStatus::tryFrom(is_string($object->scan_status) ? $object->scan_status : '');
            if ($status !== null && $status !== ScanStatus::Pending && ($status->hidesContent() || $file->origin !== Origin::System->value)) {
                ScanEvents::record($context, $file, $status->value);
            }
        }

        return ['newly_announced' => $newlyAnnounced];
    }
}
