<?php

namespace App\Domain\Files;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\ActorKind;
use App\Domain\Files\Internal\Actions\AttachFile;
use App\Domain\Files\Internal\Actions\DeleteFile;
use App\Domain\Files\Internal\Actions\FinishDeletion;
use App\Domain\Files\Internal\Actions\FinishFile;
use App\Domain\Files\Internal\Actions\ReserveFile;
use App\Domain\Files\Internal\Jobs\ScanFileObject;
use App\Domain\Files\Internal\Storage\ObjectStore;
use App\Support\Tenancy\CompanyContext;
use Closure;
use finfo;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use RuntimeException;

/** Ukládání a čtení souborů pouze za firmu aktéra. */
final readonly class Files
{
    public function __construct(private Actions $actions, private ObjectStore $store) {}

    public function storeIncoming(Actor $actor, string $contents, string $subjectType, string $subjectId, string $retentionClass): string
    {
        return $this->store($actor, $contents, $subjectType, $subjectId, $retentionClass, quarantined: true);
    }

    public function storeTrusted(Actor $actor, string $contents, string $subjectType, string $subjectId, string $retentionClass): string
    {
        if ($actor->kind !== ActorKind::System) {
            throw new LogicException('Důvěryhodný soubor vytváří jen systém.');
        }

        return $this->store($actor, $contents, $subjectType, $subjectId, $retentionClass, quarantined: false);
    }

    private function store(Actor $actor, string $contents, string $subjectType, string $subjectId, string $retentionClass, bool $quarantined): string
    {
        if (DB::transactionLevel() !== 0) {
            throw new LogicException('Soubor musí vznikat mimo otevřenou transakci.');
        }
        if (! Str::isUuid($subjectId) || ! preg_match('/^[a-z][a-z_]{0,31}$/', $subjectType) || ! preg_match('/^[a-z][a-z_]{0,31}$/', $retentionClass)) {
            throw new \InvalidArgumentException('Neplatný subjekt nebo retenční třída souboru.');
        }
        $mime = (new finfo(FILEINFO_MIME_TYPE))->buffer($contents);
        if (! is_string($mime) || $mime === '') {
            throw new RuntimeException('Typ souboru nelze zjistit z obsahu.');
        }
        $company = $actor->companyId ?? throw new LogicException('Soubor potřebuje firemního aktéra.');
        $sha256 = hash('sha256', $contents);

        return $this->synchronized($company, $sha256, function () use ($actor, $contents, $subjectType, $subjectId, $retentionClass, $quarantined, $mime, $sha256): string {
            $reservation = $this->actions->run($actor, new ReserveFile($sha256, $mime, $subjectType, $subjectId, $retentionClass, $quarantined));
            if (! $reservation->ok()) {
                throw new RuntimeException($reservation->reason ?? 'Soubor nelze rezervovat.');
            }
            $data = $reservation->data;
            $key = $data['storage_key'];
            $object = $data['object_id'];
            $file = $data['file_id'];
            if (! is_string($key) || ! is_string($object) || ! is_string($file)) {
                throw new LogicException('Rezervace souboru nevrátila očekávaná ID.');
            }
            if ($data['status'] !== 'ready') {
                $this->store->put($key, $contents);
                if (! $this->actions->run($actor, new FinishFile($object))->ok()) {
                    throw new RuntimeException('Soubor nelze dokončit.');
                }
            }
            // Každý obsah projde kontrolou virů, ať ho nahrál kdokoli (#160); i znovu nahraný
            // obsah, jehož kontrola dřív selhala.
            if (! in_array($data['scan_status'] ?? null, ['clean', 'infected'], true)) {
                ScanFileObject::dispatch($actor->companyId ?? '', $object);
            }

            return $file;
        });
    }

    public function attach(Actor $actor, string $messageId, string $fileId): string
    {
        $result = $this->actions->run($actor, new AttachFile($messageId, $fileId));
        $id = $result->data['attachment_id'] ?? null;

        return is_string($id) ? $id : throw new RuntimeException('Přílohu nelze vytvořit.');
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
            throw new RuntimeException('Soubor nebyl nalezen.');
        }
        $company = $actor->companyId ?? throw new LogicException('Soubor potřebuje firemního aktéra.');
        $sha256 = CompanyContext::run($company, function () use ($fileId) {
            $sha = DB::table('files')->join('file_objects', function (JoinClause $join) {
                $join->on('files.object_id', '=', 'file_objects.id')->on('files.company_id', '=', 'file_objects.company_id');
            })->where('files.id', $fileId)->value('file_objects.sha256');

            return $sha ?? DB::table('file_objects')->where('deleted_file_id', $fileId)->where('status', 'deleting')->value('sha256');
        });
        if (! is_string($sha256)) {
            throw new RuntimeException('Soubor nebyl nalezen.');
        }
        $this->synchronized($company, $sha256, function () use ($actor, $fileId): void {
            $result = $this->actions->run($actor, new DeleteFile($fileId));
            if (! $result->ok()) {
                throw new RuntimeException($result->reason ?? 'Soubor nelze smazat.');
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

    /**
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    private function synchronized(string $company, string $sha256, Closure $callback): mixed
    {
        $key = 'file_io:'.$company.':'.$sha256;
        DB::select('select pg_advisory_lock(hashtextextended(?, 0))', [$key]);
        try {
            return $callback();
        } finally {
            DB::select('select pg_advisory_unlock(hashtextextended(?, 0))', [$key]);
        }
    }

    /** Soubor existuje ve firmě z aktivního kontextu. */
    public function exists(string $fileId): bool
    {
        CompanyContext::active();

        return Str::isUuid($fileId) && DB::table('files')->where('id', $fileId)->exists();
    }

    /** Čtení je možné jen v aktivním kontextu firmy a po kontrole virů s výsledkem „čistý“ (#160). */
    public function read(string $fileId): string
    {
        CompanyContext::active();
        if (! Str::isUuid($fileId)) {
            throw new RuntimeException('Soubor není dostupný.');
        }
        $file = DB::table('files')->join('file_objects', function (JoinClause $join) {
            $join->on('files.object_id', '=', 'file_objects.id')->on('files.company_id', '=', 'file_objects.company_id');
        })->where('files.id', $fileId)->select('file_objects.scan_status', 'file_objects.status', 'file_objects.storage_key', 'file_objects.sha256')->first();
        if ($file === null || $file->scan_status !== 'clean' || $file->status !== 'ready' || ! is_string($file->storage_key) || ! is_string($file->sha256)) {
            throw new RuntimeException('Soubor není dostupný.');
        }
        $contents = $this->store->get($file->storage_key);
        if (! hash_equals($file->sha256, hash('sha256', $contents))) {
            throw new RuntimeException('Obsah souboru neodpovídá otisku.');
        }

        return $contents;
    }
}
