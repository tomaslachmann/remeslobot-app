<?php

namespace App\Domain\Files\Internal\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Files\FileObjectStatus;
use App\Domain\Files\Origin;
use App\Domain\Files\ScanStatus;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use LogicException;

/** Přijetí výsledku antivirové kontroly. Skener a jeho oprávnění patří do #160. */
final readonly class RecordScan implements Action
{
    public function __construct(public string $fileId, public ScanStatus $result) {}

    public function handle(ActionContext $context): array
    {
        if ($this->result === ScanStatus::Pending) {
            throw new LogicException('Výsledkem kontroly musí být clean nebo infected.');
        }
        $file = DB::table('files')->where('id', $this->fileId)->lockForUpdate()->first();
        if ($file === null) {
            throw new ModelNotFoundException('Soubor nebo související záznam nebyl nalezen.');
        }
        $objectStatus = DB::table('file_objects')->where('id', $file->object_id)->value('status');
        if ($file->origin !== Origin::Incoming->value || $objectStatus !== FileObjectStatus::Ready->value || ! $file->announced) {
            throw new LogicException('Kontrolovat lze jen dokončený příchozí soubor.');
        }
        if ($file->scan_status !== ScanStatus::Pending->value && $file->scan_status !== $this->result->value) {
            throw new LogicException('Dokončený výsledek antivirové kontroly nelze přepsat.');
        }
        if ($file->scan_status === ScanStatus::Pending->value) {
            DB::table('files')->where('id', $this->fileId)->update(['scan_status' => $this->result->value, 'updated_at' => now()]);
        }

        return [];
    }
}
