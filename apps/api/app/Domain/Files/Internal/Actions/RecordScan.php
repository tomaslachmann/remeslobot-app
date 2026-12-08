<?php

namespace App\Domain\Files\Internal\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Ceiling\ConcernsNoCustomer;
use App\Domain\Actions\Risk\ConfirmUntilGranted\ConfirmUntilGranted;
use App\Domain\Actions\Risk\WithoutArea;
use App\Domain\Files\FileObjectStatus;
use App\Domain\Files\FileRejected;
use App\Domain\Files\ScanStatus;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

/**
 * Přijetí výsledku antivirové kontroly (#160) k obsahu souboru. Výsledek je konečný a nejde ho
 * přepsat. Událost `file.scanned` dostanou všechny ohlášené vazby obsahu (i systémové), aby
 * se o skrytí dozvěděl řemeslník u každé z nich.
 */
final readonly class RecordScan implements Action, ConcernsNoCustomer, ConfirmUntilGranted, WithoutArea
{
    public function __construct(public string $fileId, public ScanStatus $result, public ?string $signature = null) {}

    /** @throws FileRejected */
    public function handle(ActionContext $context): array
    {
        if ($this->result === ScanStatus::Pending) {
            throw new FileRejected(FileRejected::INVALID_SCAN, 'Výsledkem kontroly musí být konečný stav.');
        }
        $file = DB::table('files')->where('id', $this->fileId)->first();
        if ($file === null) {
            throw new ModelNotFoundException('Soubor nebo související záznam nebyl nalezen.');
        }
        $object = DB::table('file_objects')->where('id', $file->object_id)->lockForUpdate()->first();
        $file = DB::table('files')->where('id', $this->fileId)->lockForUpdate()->first();
        if ($file === null || $object === null || $object->status !== FileObjectStatus::Ready->value || ! $file->announced || ! is_string($file->subject_type) || ! is_string($file->subject_id)) {
            throw new FileRejected(FileRejected::INVALID_SCAN, 'Kontrolovat lze jen dokončený soubor.');
        }
        if ($object->scan_status !== ScanStatus::Pending->value && $object->scan_status !== $this->result->value) {
            throw new FileRejected(FileRejected::INVALID_SCAN, 'Dokončený výsledek antivirové kontroly nelze přepsat.');
        }
        if ($object->scan_status === ScanStatus::Pending->value) {
            DB::table('file_objects')->where('id', $object->id)->update(['scan_status' => $this->result->value, 'scan_signature' => $this->signature, 'updated_at' => now()]);
            $files = DB::table('files')->where('object_id', $object->id)->where('announced', true)->get();
            foreach ($files as $incoming) {
                ScanEvents::record($context, $incoming, $this->result->value);
            }
        }

        return [];
    }
}
