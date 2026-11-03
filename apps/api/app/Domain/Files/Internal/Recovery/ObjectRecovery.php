<?php

namespace App\Domain\Files\Internal\Recovery;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\ActorKind;
use App\Domain\Files\FileObjectStatus;
use App\Domain\Files\FileRejected;
use App\Domain\Files\Internal\Actions\DeferRecovery;
use App\Domain\Files\Internal\Actions\ExpirePending;
use App\Domain\Files\Internal\Actions\FinishFile;
use App\Domain\Files\Internal\Deletion\FileDeletion;
use App\Domain\Files\Internal\Storage\ObjectMissing;
use App\Domain\Files\Internal\Storage\ObjectStore;
use App\Support\Database\SessionLock;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use RuntimeException;

/** Obnova operací souborů po pádu procesu (`files:recover`): dokončí zápis nebo výmaz, nebo pokus odloží. */
final readonly class ObjectRecovery
{
    public function __construct(private Actions $actions, private ObjectStore $store, private FileDeletion $deletion) {}

    /**
     * Obnova po pádu procesu; u chybějícího obsahu je nutné nahrání zopakovat.
     *
     * @throws FileRejected
     */
    public function recover(Actor $actor, string $objectId): bool
    {
        $company = self::companyOf($actor, $objectId);
        $object = CompanyContext::run($company, fn () => DB::table('file_objects')->where('id', $objectId)->first());
        if ($object === null) {
            return true;
        }
        if ($object->status === FileObjectStatus::Deleting->value && is_string($object->deleted_file_id)) {
            $this->deletion->delete($actor, $object->deleted_file_id);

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
    public function defer(Actor $actor, string $objectId): void
    {
        self::companyOf($actor, $objectId);
        if (! $this->actions->run($actor, new DeferRecovery($objectId))->ok()) {
            throw new LogicException('Pokus o obnovu nelze odložit.');
        }
    }

    /** Obnovu provádí jen systém firmy a jen nad objektem s platným ID; vrátí ID firmy. */
    private static function companyOf(Actor $actor, string $objectId): string
    {
        if ($actor->kind !== ActorKind::System || $actor->companyId === null || ! Str::isUuid($objectId)) {
            throw new LogicException('Obnovu souborů provádí jen systém firmy.');
        }

        return $actor->companyId;
    }
}
