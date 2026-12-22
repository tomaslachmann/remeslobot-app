<?php

namespace App\Domain\PriceList\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\Actions\Risk\FreeForUser\FreeForUser;
use App\Domain\Conversation\ConversationEntry;
use App\Domain\Conversation\Kinds\FileUser\FileUserKind;
use App\Domain\PriceList\Photos\PricePhotoReader;
use App\Support\Database\TransactionLock;
use App\Support\Tenancy\UserContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Uloží, co model z fotky přečetl (#63), ať se stejný obsah nečte (a neplatí) podruhé. Do ceníku nic nezapisuje.
 *
 * TODO(#73): výmaz `reading` a `file_id` spolu s fotkou.
 *
 * @phpstan-import-type PhotoReading from PricePhotoReader
 */
final readonly class RecordPricePhoto implements Action, CustomerNever, FreeForUser
{
    /** @param PhotoReading $reading */
    public function __construct(public string $fileId, public string $sha256, public array $reading) {}

    /** Jen fotka z vlastního rozhovoru, i při opakovaném čtení. Volá se ve firmě aktéra. */
    public static function inConversation(Actor $actor, string $fileId): bool
    {
        return $actor->actsForUser() && $actor->id !== null && UserContext::run($actor->id, fn (): bool => ConversationEntry::query()
            ->where('kind', FileUserKind::NAME)->where('body->file_id', $fileId)->exists());
    }

    /** @return array{id: string, reading: PhotoReading}|null uložené čtení fotky se stejným obsahem */
    public static function stored(string $hash): ?array
    {
        $row = DB::table('price_list_photos')->where('sha256', $hash)->first(['id', 'reading']);
        if ($row === null || ! is_string($row->id) || ! is_string($row->reading)) {
            return null;
        }
        /** @var PhotoReading $reading */
        $reading = json_decode($row->reading, true, flags: JSON_THROW_ON_ERROR);

        return ['id' => $row->id, 'reading' => $reading];
    }

    /** @throws Rejection */
    public function handle(ActionContext $context): array
    {
        if (! self::inConversation($context->actor, $this->fileId)) {
            throw new Rejection('unknown_file', 'Fotka v rozhovoru není.');
        }
        TransactionLock::acquire('price_list_photo', $context->companyId().':'.$this->sha256);
        if (self::stored($this->sha256) === null) {
            DB::table('price_list_photos')->insert([
                'id' => Str::uuid7()->toString(), 'company_id' => $context->companyId(),
                'file_id' => $this->fileId, 'sha256' => $this->sha256,
                'reading' => json_encode($this->reading, JSON_THROW_ON_ERROR), 'created_at' => now(),
            ]);
        }

        return [];
    }
}
