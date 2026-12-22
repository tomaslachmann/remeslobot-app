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

/** @phpstan-import-type PhotoLine from PricePhotoReader */
final readonly class RecordPricePhoto implements Action, CustomerNever, FreeForUser
{
    /** @param list<PhotoLine> $lines */
    public function __construct(public string $fileId, public string $sha256, public string $runKey, public array $lines) {}

    /** Jen fotka z vlastního rozhovoru, i při opakovaném čtení. Volá se ve firmě aktéra. */
    public static function inConversation(Actor $actor, string $fileId): bool
    {
        return $actor->actsForUser() && $actor->id !== null && UserContext::run($actor->id, fn (): bool => ConversationEntry::query()
            ->where('kind', FileUserKind::NAME)->where('body->file_id', $fileId)->exists());
    }

    /** @return array{run_key: string, lines: list<PhotoLine>}|null */
    public static function stored(string $hash): ?array
    {
        $row = DB::table('price_list_photos')->where('sha256', $hash)->first();
        if ($row === null || ! is_string($row->lines) || ! is_string($row->run_key)) {
            return null;
        }
        /** @var list<PhotoLine> $lines */
        $lines = json_decode($row->lines, true, flags: JSON_THROW_ON_ERROR);

        return ['run_key' => $row->run_key, 'lines' => $lines];
    }

    /** @throws Rejection */
    public function handle(ActionContext $context): array
    {
        if (! self::inConversation($context->actor, $this->fileId)) {
            throw new Rejection('unknown_file', 'Fotka v rozhovoru není.');
        }
        TransactionLock::acquire('price_list_photo', $context->companyId().':'.$this->sha256);
        if (self::stored($this->sha256) === null) {
            $lines = array_map(fn (array $line) => ['id' => Str::uuid7()->toString()] + $line, $this->lines);
            DB::table('price_list_photos')->insert([
                'id' => Str::uuid7()->toString(), 'company_id' => $context->companyId(),
                'file_id' => $this->fileId, 'sha256' => $this->sha256, 'run_key' => $this->runKey,
                'lines' => json_encode($lines, JSON_THROW_ON_ERROR), 'created_at' => now(),
            ]);
        }

        return [];
    }
}
