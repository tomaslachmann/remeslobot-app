<?php

namespace App\Domain\Files\Internal\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Rejection;
use App\Domain\Files\Subjects\FileSubjectTypes;
use App\Support\Database\TransactionLock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Rezervace obsahově adresovaného objektu i jeho samostatné retenční vazby. */
final readonly class ReserveFile implements Action
{
    public function __construct(
        public string $sha256,
        public string $mime,
        public string $subjectType,
        public string $subjectId,
        public string $retentionClass,
        public bool $quarantined,
    ) {}

    public function handle(ActionContext $context): array
    {
        $subject = app(FileSubjectTypes::class)->find($this->subjectType);
        if ($subject === null || ! $subject->exists($this->subjectId)) {
            throw new Rejection('file_subject_not_found', 'Subjekt souboru v této firmě neexistuje.');
        }
        $company = $context->companyId();
        TransactionLock::acquire('file_content', $company.':'.$this->sha256);
        $objects = DB::table('file_objects');
        $object = $objects->where('sha256', $this->sha256)->first();
        if ($object !== null && $object->status === 'deleting') {
            throw new Rejection('file_deletion_pending', 'Soubor se právě maže; opakujte nahrání.');
        }
        if ($object === null) {
            $objectId = (string) Str::uuid7();
            $key = $company.'/'.$this->sha256;
            $objects->insert([
                'id' => $objectId, 'company_id' => $company, 'sha256' => $this->sha256,
                'storage_key' => $key, 'mime' => $this->mime, 'status' => 'pending', 'created_at' => now(), 'updated_at' => now(),
            ]);
            $status = 'pending';
            $scanStatus = 'pending';
        } else {
            $objectId = $object->id;
            $key = $object->storage_key;
            $status = $object->status;
            $scanStatus = $object->scan_status;
        }
        $criteria = [
            'company_id' => $company, 'object_id' => $objectId, 'subject_type' => $this->subjectType,
            'subject_id' => $this->subjectId, 'retention_class' => $this->retentionClass, 'quarantined' => $this->quarantined,
        ];
        $existing = DB::table('files')->where($criteria)->value('id');
        $fileId = is_string($existing) ? $existing : (string) Str::uuid7();
        if ($existing === null) {
            DB::table('files')->insert(['id' => $fileId, ...$criteria, 'created_at' => now(), 'updated_at' => now()]);
        }

        return ['file_id' => $fileId, 'object_id' => $objectId, 'storage_key' => $key, 'status' => $status, 'scan_status' => $scanStatus];
    }
}
