<?php

namespace App\Domain\Files\Internal\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Ceiling\ConcernsNoCustomer;
use App\Domain\Actions\Risk\ConfirmUntilGranted\ConfirmUntilGranted;
use App\Domain\Actions\Risk\WithoutArea;
use App\Domain\Files\Events\FileConversionFailed;
use App\Domain\Files\FileObjectStatus;
use App\Domain\Files\Origin;
use App\Domain\Files\Subjects\FileSubjectTypes;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Výsledek převodu obrázku na JPEG (#1961). Úspěch: soubor dál vede na obsah JPEG, který job uložil jako dočasný
 * systémový soubor téhož předmětu a třídy uchování (`$jpegFileId`); ten se tu zruší a původní obsah, na který
 * už nic nevede, přejde do výmazu (rozhodnutí zakladatele 13. 12.: po převodu zůstane jen JPEG). Jeho fyzické
 * smazání dokončí volající, po pádu obnova (`files:recover`, `deleted_file_id` = zrušený dočasný soubor).
 * Převedený soubor si drží otisk původního obsahu (`original_sha256`): opakované nahrání téhož originálu vrátí
 * týž soubor ({@see ReserveFile}). Selhání (`null`): originál zůstane, jedna událost. Výsledek je konečný; další
 * zápis nic nezmění. `$discard`: pokus po uložení JPEG spadl, jen se zruší dočasný soubor (opakování ho uloží znovu).
 */
final readonly class RecordConversion implements Action, ConcernsNoCustomer, ConfirmUntilGranted, WithoutArea
{
    /** @param  string|null  $jpegFileId  `null` = převod selhal */
    public function __construct(public string $fileId, public ?string $jpegFileId, public bool $discard = false) {}

    /** @return array{released?: string} `released` = ID zrušeného dočasného souboru, je-li původní obsah ve výmazu */
    public function handle(ActionContext $context): array
    {
        // Obsahy před soubory a podle ID, jako ostatní akce a výmaz člověka (#1569).
        $objectIds = DB::table('files')->whereIn('id', array_filter([$this->fileId, $this->jpegFileId]))->pluck('object_id')->all();
        DB::table('file_objects')->whereIn('id', $objectIds)->orderBy('id')->lockForUpdate()->get(['id']);
        $file = DB::table('files')->where('id', $this->fileId)->lockForUpdate()->first();
        if ($file === null) {
            throw new ModelNotFoundException('Soubor nebo související záznam nebyl nalezen.');
        }
        $jpeg = $this->jpegFileId === null ? null : DB::table('files')->where('id', $this->jpegFileId)->lockForUpdate()->first();
        if ($this->discard && $jpeg === null) {
            return [];
        }
        if ($this->jpegFileId !== null && ($jpeg === null || $jpeg->origin !== Origin::System->value
            || [$jpeg->subject_type, $jpeg->subject_id, $jpeg->retention_class] !== [$file->subject_type, $file->subject_id, $file->retention_class])) {
            throw new LogicException('Převedený obsah musí být systémový soubor téhož předmětu a třídy uchování.');
        }
        $jpegObject = $jpeg?->object_id;
        if (! is_string($file->object_id) || ($jpeg !== null && ! is_string($jpegObject))) {
            throw new LogicException('Záznam souboru nemá platný obsah.');
        }
        $original = $file->object_id;
        if ($jpeg !== null) {
            DB::table('files')->where('id', $this->jpegFileId)->delete();
        }
        if ($this->discard || $file->converted_at !== null || $file->conversion_failed_at !== null) {
            return is_string($jpegObject) ? self::release($jpegObject, $this->jpegFileId) : [];
        }
        if (is_string($jpegObject)) {
            DB::table('files')->where('id', $this->fileId)->update([
                'object_id' => $jpegObject, 'converted_at' => now(), 'updated_at' => now(),
                'original_sha256' => DB::table('file_objects')->where('id', $original)->value('sha256'),
            ]);

            return self::release($original, $this->jpegFileId);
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

    /**
     * Obsah, na který už žádný soubor nevede, přejde do výmazu jako u posledního souboru ({@see DeleteFile});
     * `$goneFileId` je zrušený dočasný soubor, podle kterého výmaz dokončí volající nebo obnova.
     *
     * @return array{released?: string}
     */
    private static function release(string $objectId, string $goneFileId): array
    {
        if (DB::table('files')->where('object_id', $objectId)->exists()) {
            return [];
        }
        DB::table('file_objects')->where('id', $objectId)->update([
            'status' => FileObjectStatus::Deleting->value, 'deleted_file_id' => $goneFileId, 'recovery_attempts' => 0, 'recovery_after' => null, 'updated_at' => now(),
        ]);

        return ['released' => $goneFileId];
    }
}
