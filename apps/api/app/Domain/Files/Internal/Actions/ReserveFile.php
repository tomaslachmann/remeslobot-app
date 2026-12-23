<?php

namespace App\Domain\Files\Internal\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Ceiling\ConcernsCustomer;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\ConfirmUntilGranted\ConfirmUntilGranted;
use App\Domain\Actions\Risk\WithoutArea;
use App\Domain\Files\FileCustomer;
use App\Domain\Files\FileObjectStatus;
use App\Domain\Files\FileRejected;
use App\Domain\Files\Internal\Storage\StorageKey;
use App\Domain\Files\Origin;
use App\Domain\Files\Retention\RetentionClasses;
use App\Domain\Files\ScanStatus;
use App\Domain\Files\Subjects\FileSubjectTypes;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Rezervace obsahově adresovaného objektu i jeho samostatné retenční vazby. */
final readonly class ReserveFile implements Action, ConcernsCustomer, ConfirmUntilGranted, WithoutArea
{
    public function __construct(
        public string $sha256,
        public string $mime,
        public int $size,
        public string $subjectType,
        public string $subjectId,
        public string $retentionClass,
        public Origin $origin,
    ) {}

    public function customerId(): ?string
    {
        return FileCustomer::ofSubject($this->subjectType, $this->subjectId);
    }

    /**
     * @throws FileRejected
     * @throws Rejection subjekt, ke kterému soubor nesmí (sloučený člověk)
     */
    public function handle(ActionContext $context): array
    {
        if (app(RetentionClasses::class)->find($this->retentionClass) === null) {
            throw new FileRejected(FileRejected::UNKNOWN_RETENTION, 'Neznámá retenční třída souboru.');
        }
        $subject = app(FileSubjectTypes::class)->find($this->subjectType);
        if ($subject === null || ! $subject->exists($this->subjectId)) {
            throw new ModelNotFoundException('Soubor nebo související záznam nebyl nalezen.');
        }
        $company = $context->companyId();
        $converted = $this->converted($company);
        if ($converted !== null) {
            return $converted;
        }
        $objects = DB::table('file_objects');
        // Pod zámkem: výmaz člověka maže poslední vazbu bez zámku obsahu `file_io`, nová vazba na mazaný obsah nesmí vzniknout.
        $object = $objects->where('sha256', $this->sha256)->lockForUpdate()->first();
        if ($object !== null && $object->status === FileObjectStatus::Deleting->value) {
            // Další nahrání přerušený výmaz pod zámkem nejdřív dokončí (`Files::store`), proto „hned“.
            throw new FileRejected(FileRejected::DELETION_PENDING, 'Soubor se právě maže; nahrání půjde hned zopakovat.');
        }
        if ($object === null) {
            $objectId = (string) Str::uuid7();
            $key = StorageKey::for($company, $this->sha256);
            $objects->insert([
                'id' => $objectId, 'company_id' => $company, 'sha256' => $this->sha256,
                'storage_key' => $key, 'mime' => $this->mime, 'size' => $this->size, 'scan_status' => ($this->origin === Origin::System ? ScanStatus::Clean : ScanStatus::Pending)->value, 'status' => FileObjectStatus::Pending->value, 'created_at' => now(), 'updated_at' => now(),
            ]);
            $status = FileObjectStatus::Pending->value;
        } else {
            $objectId = $object->id;
            $key = $object->storage_key;
            $status = $object->status;
            // Nový pokus uživatele nesmí zdědit odklad předchozí neúspěšné obnovy.
            $objects->where('id', $objectId)->update(['recovery_attempts' => 0, 'recovery_after' => null, 'updated_at' => now()]);
        }
        if ($object !== null && ScanStatus::tryFrom(is_string($object->scan_status) ? $object->scan_status : '')?->hidesContent() === true && $this->origin === Origin::System) {
            throw new FileRejected(FileRejected::INFECTED, 'Zavirovaný obsah nelze použít.');
        }
        $criteria = [
            'company_id' => $company, 'object_id' => $objectId, 'subject_type' => $this->subjectType,
            'subject_id' => $this->subjectId, 'retention_class' => $this->retentionClass, 'origin' => $this->origin->value,
        ];
        $existing = DB::table('files')->where($criteria)->value('id');
        $fileId = is_string($existing) ? $existing : (string) Str::uuid7();
        if ($existing === null) {
            DB::table('files')->insert(['id' => $fileId, ...$criteria, 'created_at' => now(), 'updated_at' => now()]);
        }

        return ['file_id' => $fileId, 'object_id' => $objectId, 'storage_key' => $key, 'status' => $status];
    }

    /**
     * Soubor téhož předmětu, třídy a původu, který vznikl z tohoto obsahu a převedl se na JPEG (#1961; originál
     * se po převodu smaže): opakované nahrání téhož originálu dostane týž soubor jako před převodem, ne další.
     *
     * @return array{file_id: string, object_id: string, storage_key: string, status: string}|null
     */
    private function converted(string $company): ?array
    {
        $file = DB::table('files')->join('file_objects', function (JoinClause $join) {
            $join->on('files.object_id', '=', 'file_objects.id')->on('files.company_id', '=', 'file_objects.company_id');
        })->where([
            'files.company_id' => $company, 'files.original_sha256' => $this->sha256, 'files.subject_type' => $this->subjectType,
            'files.subject_id' => $this->subjectId, 'files.retention_class' => $this->retentionClass, 'files.origin' => $this->origin->value,
        ])->orderBy('files.id')->first(['files.id', 'files.object_id', 'file_objects.storage_key', 'file_objects.status']);
        if ($file === null || ! is_string($file->id) || ! is_string($file->object_id) || ! is_string($file->storage_key) || ! is_string($file->status)) {
            return null;
        }

        return ['file_id' => $file->id, 'object_id' => $file->object_id, 'storage_key' => $file->storage_key, 'status' => $file->status];
    }
}
