<?php

namespace App\Domain\Rooms;

use App\Support\Tenancy\BelongsToCompany;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Zpráva v místnosti (CONTEXT: Zpráva), kořen agregátu. Vždy s autorem a kanálem.
 *
 * @property string $id
 * @property string $company_id
 * @property string $room_id
 * @property string|null $job_id kapitola zakázky, o které zpráva mluví (nullable do #29/#137)
 * @property MessageDirection $direction
 * @property AuthorKind $author_kind
 * @property string|null $author_person_id
 * @property string $channel
 * @property string $body
 * @property string|null $provider
 * @property string|null $provider_message_id
 * @property int $version
 */
final class RoomMessage extends Model
{
    use BelongsToCompany, HasUuids;

    protected $table = 'room_messages';

    protected $guarded = [];

    /**
     * Čas s mikrosekundami: pořadí zpráv v místnosti je (`created_at`, `id`). Při zápisu ho
     * přepíše trigger časem databáze (`clock_timestamp()`), i když ho volající zadá; čas od
     * poskytovatele patří do vlastního sloupce. Po zápisu se čas načte z databáze, aby model
     * nedržel čas PHP.
     */
    protected $dateFormat = 'Y-m-d H:i:s.uO';

    protected static function booted(): void
    {
        self::created(function (self $message): void {
            $message->setRawAttributes([...$message->getAttributes(), 'created_at' => $message->newQuery()->whereKey($message->id)->value('created_at')], sync: true);
        });
    }

    protected function casts(): array
    {
        return [
            'direction' => MessageDirection::class,
            'author_kind' => AuthorKind::class,
            'version' => 'integer',
        ];
    }
}
