<?php

namespace App\Domain\Files;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\ActorKind;
use App\Domain\Ai\Image;
use App\Domain\Company\Membership;
use App\Domain\Files\Content\ContentPolicy;
use App\Domain\Files\Internal\Actions\AttachFile;
use App\Domain\Files\Internal\Actions\DetachFile;
use App\Domain\Files\Internal\Actions\FinishDeletion;
use App\Domain\Files\Internal\Actions\FinishFile;
use App\Domain\Files\Internal\Actions\RecordScan;
use App\Domain\Files\Internal\Actions\ReserveFile;
use App\Domain\Files\Internal\Deletion\FileDeletion;
use App\Domain\Files\Internal\Jobs\ScanFileObject;
use App\Domain\Files\Internal\Recovery\ObjectRecovery;
use App\Domain\Files\Internal\Storage\ObjectStore;
use App\Domain\Files\Reading\FileReaders;
use App\Domain\Files\Reading\FileText;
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
    public function __construct(
        private Actions $actions,
        private ObjectStore $store,
        private ContentPolicy $policy,
        private FileDeletion $deletion,
        private ObjectRecovery $recovery,
        private FileReaders $readers,
    ) {}

    /**
     * @param  resource  $contents
     * @param  string|null  $mediaType  jen formáty tohoto typu média ({@see ContentPolicy::MEDIA_TYPE_NAMES}), jinak všechny povolené
     *
     * @throws FileRejected
     */
    public function storeIncoming(Actor $actor, mixed $contents, string $subjectType, string $subjectId, string $retentionClass, ?string $mediaType = null): string
    {
        return $this->store($actor, $contents, $subjectType, $subjectId, $retentionClass, Origin::Incoming, $mediaType);
    }

    /**
     * @param  resource  $contents
     *
     * @throws FileRejected
     */
    public function storeTrusted(Actor $actor, mixed $contents, string $subjectType, string $subjectId, string $retentionClass): string
    {
        if ($actor->kind !== ActorKind::System) {
            throw new LogicException('Důvěryhodný soubor vytváří jen systém.');
        }

        return $this->store($actor, $contents, $subjectType, $subjectId, $retentionClass, origin: Origin::System);
    }

    /**
     * @param  resource  $contents
     *
     * @throws FileRejected
     */
    private function store(Actor $actor, mixed $contents, string $subjectType, string $subjectId, string $retentionClass, Origin $origin, ?string $mediaType = null): string
    {
        if (DB::transactionLevel() !== 0) {
            throw new LogicException('Soubor musí vznikat mimo otevřenou transakci.');
        }
        if (! Str::isUuid($subjectId)) {
            throw new ModelNotFoundException('Soubor nebo související záznam nebyl nalezen.');
        }
        $company = $actor->companyId ?? throw new LogicException('Soubor potřebuje firemního aktéra.');
        if (($wait = MaintenanceWindow::secondsLeft()) !== null) {
            throw new FileRejected(FileRejected::MAINTENANCE, 'Probíhá noční údržba kontroly virů, soubor půjde nahrát za chvíli.', ['retry_after' => $wait]);
        }
        $prepared = $this->policy->prepare($contents, $mediaType);
        try {
            return SessionLock::run('file_io', $company.':'.$prepared->sha256, function () use ($actor, $subjectType, $subjectId, $retentionClass, $origin, $prepared): string {
                $deleting = CompanyContext::run($actor->companyId ?? '', fn () => DB::table('file_objects')->where('sha256', $prepared->sha256)->where('status', FileObjectStatus::Deleting->value)->first());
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
                ['storage_key' => $key, 'object_id' => $object, 'file_id' => $file, 'status' => $status] = $reservation->data;
                if (! is_string($key) || ! is_string($object) || ! is_string($file)) {
                    throw new LogicException('Rezervace souboru nevrátila očekávaná ID.');
                }
                if ($status !== FileObjectStatus::Ready->value) {
                    $this->store->put($key, $prepared->stream);
                }
                try {
                    $finished = $this->actions->run($actor, new FinishFile($object, $file));
                } catch (ModelNotFoundException) {
                    throw FileRejected::erasedMeanwhile();
                }
                if (! $finished->ok()) {
                    throw new LogicException('Soubor nelze dokončit.');
                }
                // Novou vazbu pošle ke kontrole konzument `file.stored`; tady jen opakované nahrání
                // už ohlášené vazby, třeba po selhané kontrole (#160). Job bez verdiktu nic nedělá.
                if (($finished->data['newly_announced'] ?? true) === false) {
                    ScanFileObject::dispatch($actor->companyId ?? '', $object);
                }

                return $file;
            });
        } finally {
            fclose($prepared->stream);
        }
    }

    /** @throws FileRejected */
    public function attach(Actor $actor, string $messageId, string $fileId): string
    {
        $result = $this->actions->run($actor, new AttachFile($messageId, $fileId));
        if (! $result->ok()) {
            throw FileRejected::fromResult($result, 'Přílohu nelze vytvořit.');
        }
        $id = $result->data['attachment_id'] ?? null;

        return is_string($id) ? $id : throw new RuntimeException('Přílohu nelze vytvořit.');
    }

    /**
     * Příloha je samostatný agregát modulu Files; před výmazem souboru ji odeber.
     *
     * @throws FileRejected
     */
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

    /**
     * Výmaz volá řízený systémový proces; retenční pravidla a #73 zůstávají na volajícím.
     *
     * @throws FileRejected|ModelNotFoundException
     */
    public function delete(Actor $actor, string $fileId): void
    {
        $this->deletion->delete($actor, $fileId);
    }

    /**
     * Obnova po pádu procesu; u chybějícího obsahu je nutné nahrání zopakovat.
     *
     * @throws FileRejected
     */
    public function recover(Actor $actor, string $objectId): bool
    {
        return $this->recovery->recover($actor, $objectId);
    }

    /** Odložení dalšího pokusu o obnovu technického stavu. */
    public function deferRecovery(Actor $actor, string $objectId): void
    {
        $this->recovery->defer($actor, $objectId);
    }

    /**
     * Výsledek předává pouze systémový proces antivirové kontroly (#160).
     *
     * @throws FileRejected
     */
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
     * Obsah čistého souboru pro aktivního člena firmy, nebo za systém firmy jen soubor jmenovaného předmětu
     * (`$subjectType`, `$subjectId`; PDF dokladu za odkaz do portálu, #278). Systém bez předmětu nebo se souborem
     * jiného předmětu nedostane nic, ať systémové čtení nikdy nevydá libovolný soubor firmy; který předmět smí
     * zákazník vidět, hlídá volající. Člen firmy předmět jmenovat nemusí; když ho jmenuje, platí i pro něj.
     * Jiný aktér (zákazník přes odkaz, parťák) dostane 404. Volající stream zavře.
     * Model smí obsah zpracovat pouze přes extrakci (#105) nebo jako obrázek portu ({@see self::image()})
     * a text ({@see self::text()}), nikoli tímto rozhraním.
     *
     * @return resource
     */
    public function read(Actor $actor, string $fileId, ?string $subjectType = null, ?string $subjectId = null): mixed
    {
        return $this->content($actor, $fileId, $subjectType, $subjectId)['stream'];
    }

    /**
     * Totéž čtení jako {@see self::read()} se stejnými pravidly přístupu, navíc s typem a velikostí pro odpověď
     * HTTP. Volající stream zavře.
     *
     * @return array{stream: resource, mime: string, size: int}
     */
    public function content(Actor $actor, string $fileId, ?string $subjectType = null, ?string $subjectId = null): array
    {
        $company = $actor->companyId;
        $member = $actor->kind === ActorKind::Tradesman && $actor->id !== null;
        $subject = $subjectType !== null && $subjectId !== null && Str::isUuid($subjectId) ? [$subjectType, strtolower($subjectId)] : null;
        $system = $actor->kind === ActorKind::System && $subject !== null;
        if ((! $member && ! $system) || $company === null || ! Str::isUuid($fileId)) {
            throw new ModelNotFoundException('Soubor nebo související záznam nebyl nalezen.');
        }

        return CompanyContext::run($company, function () use ($actor, $member, $fileId, $subject) {
            $file = $this->readable($member ? $actor->id : null, $fileId, $subject);
            $stream = $this->store->get($file['storage_key']);
            $stat = fstat($stream);
            if ($stat === false || $stat['size'] !== $file['size']) {
                fclose($stream);
                throw new RuntimeException('Velikost uloženého souboru nesouhlasí.');
            }

            return ['stream' => $stream, 'mime' => $file['mime'], 'size' => $file['size']];
        });
    }

    /**
     * Čistý obrázek pro port modelu (#504): typ média, odkaz a otisk, žádná data. Obsah načte až
     * překladač z disku `ai.images.disk`, který míří na kořen úložiště souborů, a ověří otisk;
     * do záznamu volání jde jen odkaz a otisk. Za člena firmy, sám nebo přes parťáka.
     *
     * @return Image|null `null`, když typ souboru model neumí (třeba HEIC)
     */
    public function image(Actor $actor, string $fileId): ?Image
    {
        $file = $this->forModel($actor, $fileId);

        return in_array($file['mime'], Image::MEDIA_TYPES, true) ? new Image($file['mime'], $file['storage_key'], $file['sha256']) : null;
    }

    /**
     * Text dokumentu pro model (#2284): cizí obsah, který volající předá jen jako data po karanténě (#105). Čte se až na
     * vyžádání a tady se neukládá. Za člena firmy, sám nebo přes parťáka.
     *
     * @return FileText|null `null`, když z typu souboru text číst neumíme (obrázek, zvuk)
     */
    public function text(Actor $actor, string $fileId): ?FileText
    {
        $file = $this->forModel($actor, $fileId);
        $reader = $this->readers->for($file['mime']);
        if ($reader === null) {
            return null;
        }
        $contents = $this->store->get($file['storage_key']);
        try {
            return FileText::read($reader, $file['mime'], $contents);
        } finally {
            fclose($contents);
        }
    }

    /** @return array{storage_key: string, mime: string, sha256: string, size: int} čitelný soubor pro model za člena firmy, jinak 404 */
    private function forModel(Actor $actor, string $fileId): array
    {
        if (! $actor->actsForUser() || $actor->id === null || $actor->companyId === null || ! Str::isUuid($fileId)) {
            throw new ModelNotFoundException('Soubor nebo související záznam nebyl nalezen.');
        }

        return CompanyContext::run($actor->companyId, fn (): array => $this->readable($actor->id, $fileId));
    }

    /**
     * Oznámený, čistý a hotový soubor firmy z kontextu pro aktivního člena `$userId`, nebo za systém (`null`);
     * se `$subject` (typ a ID předmětu) jen soubor toho předmětu. Jinak 404.
     *
     * @param  array{0: string, 1: string}|null  $subject
     * @return array{storage_key: string, mime: string, sha256: string, size: int}
     */
    private function readable(?string $userId, string $fileId, ?array $subject = null): array
    {
        if ($userId !== null && Membership::activeFor($userId) === null) {
            throw new ModelNotFoundException('Soubor nebo související záznam nebyl nalezen.');
        }
        $file = DB::table('files')->join('file_objects', function (JoinClause $join) {
            $join->on('files.object_id', '=', 'file_objects.id')->on('files.company_id', '=', 'file_objects.company_id');
        })->where('files.id', $fileId)->when($subject !== null, fn ($query) => $query->where('files.subject_type', $subject[0] ?? '')->where('files.subject_id', $subject[1] ?? ''))->select('file_objects.scan_status', 'files.announced', 'file_objects.status', 'file_objects.storage_key', 'file_objects.size', 'file_objects.mime', 'file_objects.sha256')->first();
        if ($file === null || ! $file->announced || $file->scan_status !== ScanStatus::Clean->value || $file->status !== FileObjectStatus::Ready->value
            || ! is_string($file->storage_key) || ! is_string($file->mime) || ! is_string($file->sha256) || ! is_numeric($file->size)) {
            throw new ModelNotFoundException('Soubor nebo související záznam nebyl nalezen.');
        }

        return ['storage_key' => $file->storage_key, 'mime' => $file->mime, 'sha256' => $file->sha256, 'size' => (int) $file->size];
    }
}
