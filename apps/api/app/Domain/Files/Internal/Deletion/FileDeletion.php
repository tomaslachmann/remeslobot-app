<?php

namespace App\Domain\Files\Internal\Deletion;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\ActorKind;
use App\Domain\Files\FileObjectStatus;
use App\Domain\Files\FileRejected;
use App\Domain\Files\Internal\Actions\DeleteFile;
use App\Domain\Files\Internal\Actions\FinishDeletion;
use App\Domain\Files\Internal\Storage\ObjectStore;
use App\Support\Database\SessionLock;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use RuntimeException;

/**
 * Výmaz souboru i jeho uloženého obsahu pod zámkem objektu (pro `Files::delete` a obnovu).
 *
 * TODO(#1569): výmaz nahraného obrázku smaže i jeho převedenou podobu (`files.converted_file_id`, #1961); dnes
 * smazání převedeného souboru jen vynuluje odkaz a výmaz originálu převedený soubor nechá.
 */
final readonly class FileDeletion
{
    public function __construct(private Actions $actions, private ObjectStore $store) {}

    /** @throws FileRejected */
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
}
