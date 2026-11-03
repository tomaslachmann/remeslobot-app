<?php

namespace App\Domain\Files;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\ActorKind;
use App\Domain\Company\Membership;
use App\Domain\Files\Content\ContentPolicy;
use App\Domain\Files\Internal\Actions\AttachFile;
use App\Domain\Files\Internal\Actions\DeferRecovery;
use App\Domain\Files\Internal\Actions\DeleteFile;
use App\Domain\Files\Internal\Actions\DetachFile;
use App\Domain\Files\Internal\Actions\ExpirePending;
use App\Domain\Files\Internal\Actions\FinishDeletion;
use App\Domain\Files\Internal\Actions\FinishFile;
use App\Domain\Files\Internal\Actions\RecordScan;
use App\Domain\Files\Internal\Actions\ReserveFile;
use App\Domain\Files\Internal\Jobs\ScanFileObject;
use App\Domain\Files\Internal\Storage\ObjectMissing;
use App\Domain\Files\Internal\Storage\ObjectStore;
use App\Domain\Files\Scanning\MaintenanceWindow;
use App\Support\Database\SessionLock;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use RuntimeException;

/** Ukládání a čtení souborů pouze za firmu aktéra. */
final readonly class Files
{
    public function __construct(private Actions $actions, private ObjectStore $store, private ContentPolicy $policy) {}

    /** @param resource $contents */
    public function storeIncoming(Actor $actor, mixed $contents, string $subjectType, string $subjectId, string $retentionClass): string
    {
        return $this->store($actor, $contents, $subjectType, $subjectId, $retentionClass, origin: Origin::Incoming);
    }

    /** @param resource $contents */
    public function storeTrusted(Actor $actor, mixed $contents, string $subjectType, string $subjectId, string $retentionClass): string
    {
        if ($actor->kind !== ActorKind::System) {
            throw new LogicException('Důvěryhodný soubor vytváří jen systém.');
        }

        return $this->store($actor, $contents, $subjectType, $subjectId, $retentionClass, origin: Origin::System);
    }

    /** @param resource $contents */
    private function store(Actor $actor, mixed $contents, string $subjectType, string $subjectId, string $retentionClass, Origin $origin): string
    {
        if (DB::transactionLevel() !== 0) {
            throw new LogicException('Soubor musí vznikat mimo otevřenou transakci.');
        }
        if (! Str::isUuid($subjectId)) {
            throw new ModelNotFoundException('Soubor nebo související záznam nebyl nalezen.');
        }
        $company = $actor->companyId ?? throw new LogicException('Soubor potřebuje firemního aktéra.');
        if (($wait = MaintenanceWindow::secondsLeft()) !== null) {
            throw new FileRejected(FileRejected::MAINTENANCE, 'Probíhá noční údržba kontroly virů, nahrajte soubor za chvíli.', ['retry_after' => $wait]);
        }
        $prepared = $this->policy->prepare($contents);
        try {
            return SessionLock::run('file_io', $company.':'.$prepared->sha256, function () use ($actor, $subjectType, $subjectId, $retentionClass, $origin, $prepared): string {
                $deleting = CompanyContext::run($actor->companyId ?? '', fn () => DB::table('file_objects')
                    ->where('sha256', $prepared->sha256)->where('status', FileObjectStatus::Deleting->value)->first());
                if ($deleting !== null && is_string($deleting->storage_key) && is_string($deleting->id)) {
                    $this->store->delete($deleting->storage_key);
                    if (! $this->actions->run($actor, new FinishDeletion($deleting->id))->ok()) {
                        throw new LogicException('Předchozí výmaz nelze dokončit.');
                    }
                }
                $reservation = $this->actions->run($actor, new ReserveFile($prepared->sha256, $prepared->mime, $prepared->size, $subjectType, $subjectId, $retentionClass, $origin));
                if (! $reservation->ok()) {
                    throw FileRejected::fromResult($reservation, 'Soubor nelze rezervovat.');
                }
                $data = $reservation->data;
                $key = $data['storage_key'];
                $object = $data['object_id'];
                $file = $data['file_id'];
                if (! is_string($key) || ! is_string($object) || ! is_string($file)) {
                    throw new LogicException('Rezervace souboru nevrátila očekávaná ID.');
                }
                if ($data['status'] !== FileObjectStatus::Ready->value) {
                    $this->store->put($key, $prepared->stream);
                }
                if (! $this->actions->run($actor, new FinishFile($object, $file))->ok()) {
                    throw new LogicException('Soubor nelze dokončit.');
                }
                // Antivirová kontrola (#160); job nic nedělá, když už obsah verdikt má.
                ScanFileObject::dispatch($actor->companyId ?? '', $object);

                return $file;
            });
        } finally {
            fclose($prepared->stream);
        }
    }

    public function attach(Actor $actor, string $messageId, string $fileId): string
    {
        $result = $this->actions->run($actor, new AttachFile($messageId, $fileId));
        if (! $result->ok()) {
            throw FileRejected::fromResult($result, 'Přílohu nelze vytvořit.');
        }
        $id = $result->data['attachment_id'] ?? null;

        return is_string($id) ? $id : throw new RuntimeException('Přílohu nelze vytvořit.');
    }

    /** Příloha je samostatný agregát modulu Files; před výmazem souboru ji odeber. */
    public function detach(Actor $actor, string $attachmentId): void
    {
        if ($actor->kind !== ActorKind::System) {
            throw new LogicException('Odebrání přílohy provádí jen systémový proces.');
        }
        $result = $this->actions->run($actor, new DetachFile($attachmentId));
        if (! $result->ok()) {
            throw FileRejected::fromResult($result, 'Přílohu nelze odebrat.');
        }
    }

    /** Výmaz volá řízený systémový proces; retenční pravidla a #73 zůstávají na volajícím. */
    public function delete(Actor $actor, string $fileId): void
    {
        if ($actor->kind !== ActorKind::System) {
            throw new LogicException('Výmaz souboru provádí jen systémový proces.');
        }
        if (DB::transactionLevel() !== 0) {
            throw new LogicException('Soubor musí být smazán mimo otevřenou transakci.');
        }
        if (! Str::isUuid($fileId)) {
            throw new ModelNotFoundException('Soubor nebo související záznam nebyl nalezen.');
        }
        $company = $actor->companyId ?? throw new LogicException('Soubor potřebuje firemního aktéra.');
        $sha256 = CompanyContext::run($company, function () use ($fileId) {
            $sha = DB::table('files')->join('file_objects', function (JoinClause $join) {
                $join->on('files.object_id', '=', 'file_objects.id')->on('files.company_id', '=', 'file_objects.company_id');
            })->where('files.id', $fileId)->value('file_objects.sha256');

            return $sha ?? DB::table('file_objects')->where('deleted_file_id', $fileId)->where('status', FileObjectStatus::Deleting->value)->value('sha256');
        });
        if (! is_string($sha256)) {
            throw new ModelNotFoundException('Soubor nebo související záznam nebyl nalezen.');
        }
        SessionLock::run('file_io', $company.':'.$sha256, function () use ($actor, $fileId): void {
            $result = $this->actions->run($actor, new DeleteFile($fileId));
            if (! $result->ok()) {
                throw FileRejected::fromResult($result, 'Soubor nelze smazat.');
            }
            $key = $result->data['storage_key'] ?? null;
            $object = $result->data['object_id'] ?? null;
            if (is_string($key) && is_string($object)) {
                $this->store->delete($key);
                if (! $this->actions->run($actor, new FinishDeletion($object))->ok()) {
                    throw new RuntimeException('Výmaz souboru nelze dokončit.');
                }
            }
        });
    }

    /** Obnova po pádu procesu; u chybějícího obsahu je nutné nahrání zopakovat. */
    public function recover(Actor $actor, string $objectId): bool
    {
        if ($actor->kind !== ActorKind::System || $actor->companyId === null || ! Str::isUuid($objectId)) {
            throw new LogicException('Obnovu souborů provádí jen systém firmy.');
        }
        $company = $actor->companyId;
        $object = CompanyContext::run($company, fn () => DB::table('file_objects')->where('id', $objectId)->first());
        if ($object === null) {
            return true;
        }
        if ($object->status === FileObjectStatus::Deleting->value && is_string($object->deleted_file_id)) {
            $this->delete($actor, $object->deleted_file_id);

            return true;
        }
        if (! is_string($object->sha256)) {
            throw new LogicException('Objekt souboru nemá otisk.');
        }

        return SessionLock::run('file_io', $company.':'.$object->sha256, function () use ($actor, $company, $objectId): bool {
            $object = CompanyContext::run($company, fn () => DB::table('file_objects')->where('id', $objectId)->first());
            if ($object === null || $object->status === FileObjectStatus::Deleting->value) {
                return $object === null;
            }
            if (! is_string($object->storage_key) || ! is_string($object->sha256)) {
                throw new LogicException('Objekt souboru nemá klíč nebo otisk.');
            }
            try {
                $stream = $this->store->get($object->storage_key);
            } catch (ObjectMissing) {
                if ($object->status !== FileObjectStatus::Pending->value || ! is_string($object->created_at) || now()->parse($object->created_at)->isAfter(now()->subDay())) {
                    return false;
                }
                $expiration = $this->actions->run($actor, new ExpirePending($objectId));
                if (! $expiration->ok()) {
                    throw FileRejected::fromResult($expiration, 'Osiřelý objekt nelze uklidit.');
                }
                if (($expiration->data['expired'] ?? false) === true) {
                    report(new RuntimeException('Neúplný objekt souboru byl po lhůtě odstraněn.'));

                    return true;
                }

                return false;
            }
            try {
                $hash = hash_init('sha256');
                hash_update_stream($hash, $stream);
                if (! hash_equals($object->sha256, hash_final($hash))) {
                    throw new RuntimeException('Obnovovaný soubor neodpovídá otisku.');
                }
            } finally {
                fclose($stream);
            }
            $fileIds = CompanyContext::run($company, fn () => DB::table('files')->where('object_id', $objectId)->where('announced', false)->pluck('id')->all());
            foreach ($fileIds as $fileId) {
                if (! is_string($fileId) || ! $this->actions->run($actor, new FinishFile($objectId, $fileId))->ok()) {
                    throw new LogicException('Obnovený soubor nelze dokončit.');
                }
            }

            return true;
        });
    }

    /** Odložení dalšího pokusu o obnovu technického stavu. */
    public function deferRecovery(Actor $actor, string $objectId): void
    {
        if ($actor->kind !== ActorKind::System || $actor->companyId === null || ! Str::isUuid($objectId)) {
            throw new LogicException('Obnovu souborů provádí jen systém firmy.');
        }
        if (! $this->actions->run($actor, new DeferRecovery($objectId))->ok()) {
            throw new LogicException('Pokus o obnovu nelze odložit.');
        }
    }

    /** Soubor existuje ve firmě z aktivního kontextu (subjekt návrhu, #160). */
    public function exists(string $fileId): bool
    {
        CompanyContext::active();

        return Str::isUuid($fileId) && DB::table('files')->where('id', $fileId)->exists();
    }

    /** Výsledek předává pouze systémový proces antivirové kontroly (#160). */
    public function recordScan(Actor $actor, string $fileId, ScanStatus $result, ?string $signature = null): void
    {
        if ($actor->kind !== ActorKind::System || ! Str::isUuid($fileId)) {
            throw new LogicException('Výsledek kontroly přijímá jen systém pro platné ID.');
        }
        $outcome = $this->actions->run($actor, new RecordScan($fileId, $result, $signature));
        if (! $outcome->ok()) {
            throw FileRejected::fromResult($outcome, 'Výsledek kontroly nelze uložit.');
        }
    }

    /**
     * Obsah čistého souboru pro aktivního člena firmy; volající stream zavře.
     * Model smí obsah zpracovat pouze přes extrakci (#105), nikoli tímto rozhraním.
     *
     * @return resource
     */
    public function read(Actor $actor, string $fileId): mixed
    {
        $company = $actor->companyId;
        if ($actor->kind !== ActorKind::Tradesman || $actor->id === null || $company === null || ! Str::isUuid($fileId)) {
            throw new ModelNotFoundException('Soubor nebo související záznam nebyl nalezen.');
        }

        return CompanyContext::run($company, function () use ($actor, $fileId) {
            if (Membership::activeFor($actor->id) === null) {
                throw new ModelNotFoundException('Soubor nebo související záznam nebyl nalezen.');
            }
            $file = DB::table('files')->join('file_objects', function (JoinClause $join) {
                $join->on('files.object_id', '=', 'file_objects.id')->on('files.company_id', '=', 'file_objects.company_id');
            })->where('files.id', $fileId)->select('files.origin', 'file_objects.scan_status', 'files.announced', 'file_objects.status', 'file_objects.storage_key', 'file_objects.size')->first();
            if ($file === null || ! $file->announced || $file->scan_status !== ScanStatus::Clean->value || $file->status !== FileObjectStatus::Ready->value || ! is_string($file->storage_key)) {
                throw new ModelNotFoundException('Soubor nebo související záznam nebyl nalezen.');
            }
            $stream = $this->store->get($file->storage_key);
            $stat = fstat($stream);
            if ($stat === false || ! is_numeric($file->size) || $stat['size'] !== (int) $file->size) {
                fclose($stream);
                throw new RuntimeException('Velikost uloženého souboru nesouhlasí.');
            }

            return $stream;
        });
    }
}
