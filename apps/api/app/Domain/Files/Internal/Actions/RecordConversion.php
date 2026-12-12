<?php

namespace App\Domain\Files\Internal\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Ceiling\ConcernsNoCustomer;
use App\Domain\Actions\Risk\ConfirmUntilGranted\ConfirmUntilGranted;
use App\Domain\Actions\Risk\WithoutArea;
use App\Domain\Files\Events\FileConversionFailed;
use App\Domain\Files\Subjects\FileSubjectTypes;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Výsledek převodu obrázku na JPEG (#1961): převedený soubor vedle originálu, nebo selhání s jednou událostí.
 * Výsledek je konečný; další zápis (opakovaný job, pozdní selhání po úspěchu) nic nezmění.
 */
final readonly class RecordConversion implements Action, ConcernsNoCustomer, ConfirmUntilGranted, WithoutArea
{
    /** @param  string|null  $convertedFileId  `null` = převod selhal */
    public function __construct(public string $fileId, public ?string $convertedFileId) {}

    public function handle(ActionContext $context): array
    {
        $file = DB::table('files')->where('id', $this->fileId)->lockForUpdate()->first();
        if ($file === null) {
            throw new ModelNotFoundException('Soubor nebo související záznam nebyl nalezen.');
        }
        if ($file->converted_file_id !== null || $file->conversion_failed_at !== null) {
            return [];
        }
        if ($this->convertedFileId !== null) {
            $sameSubject = DB::table('files')->where('id', $this->convertedFileId)
                ->where('subject_type', $file->subject_type)->where('subject_id', $file->subject_id)->exists();
            if (! $sameSubject) {
                throw new LogicException('Převedený soubor musí patřit ke stejnému předmětu jako originál.');
            }
            DB::table('files')->where('id', $this->fileId)->update(['converted_file_id' => $this->convertedFileId, 'updated_at' => now()]);

            return [];
        }
        DB::table('files')->where('id', $this->fileId)->update(['conversion_failed_at' => now(), 'updated_at' => now()]);
        if (! is_string($file->subject_type) || ! is_string($file->subject_id)) {
            throw new LogicException('Záznam souboru nemá platný předmět.');
        }
        $context->record(FileConversionFailed::class, $this->fileId, [
            'job_id' => app(FileSubjectTypes::class)->get($file->subject_type)->jobId($file->subject_id),
        ]);

        return [];
    }
}
