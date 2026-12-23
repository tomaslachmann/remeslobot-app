<?php

namespace App\Domain\Files;

use App\Domain\Actions\ActionContext;
use App\Domain\Files\Events\AttachmentRemoved;
use App\Domain\Rooms\RoomMessage;
use Illuminate\Support\Facades\DB;

/**
 * Odebrání příloh od zpráv uvnitř běžící akce: vazba zmizí a zapíše se událost, soubor sám zůstává ve své třídě uchování.
 * Volá ho odebrání jedné přílohy a výmaz člověka, který zprávy maže (#1569).
 */
final class MessageAttachments
{
    /** Odebere přílohu `$attachmentId`; `false`, když ji firma nemá. */
    public static function detach(ActionContext $context, string $attachmentId): bool
    {
        return self::remove($context, 'id', [$attachmentId]) === 1;
    }

    /**
     * Odebere všechny přílohy zpráv `$messageIds`.
     *
     * @param  list<string>  $messageIds
     */
    public static function detachAll(ActionContext $context, array $messageIds): void
    {
        self::remove($context, 'message_id', $messageIds);
    }

    /**
     * @param  list<string>  $ids
     * @return int kolik příloh se odebralo
     */
    private static function remove(ActionContext $context, string $column, array $ids): int
    {
        $rows = DB::table('attachments')->whereIn($column, $ids)->orderBy('id')->lockForUpdate()->get(['id', 'message_id', 'file_id']);
        $jobs = RoomMessage::query()->whereIn('id', $rows->pluck('message_id')->unique()->all())->pluck('job_id', 'id');
        DB::table('attachments')->whereIn('id', $rows->pluck('id')->all())->delete();
        foreach ($rows as $row) {
            if (is_string($row->id) && is_string($row->message_id)) {
                $context->record(AttachmentRemoved::class, $row->id, [
                    'message_id' => $row->message_id, 'file_id' => $row->file_id, 'job_id' => $jobs->get($row->message_id),
                ]);
            }
        }

        return $rows->count();
    }
}
