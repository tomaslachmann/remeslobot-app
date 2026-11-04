<?php

namespace App\Domain\Conversation\Seen;

use App\Domain\Conversation\Actions\MarkSeen;
use App\Support\Tenancy\BelongsToCompany;
use App\Support\Tenancy\BelongsToUser;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Minule v rozhovoru uživatele (CONTEXT: Minule): `seq` posledního záznamu, který viděl, a kdy
 * se to naposledy posunulo. Mění ho jen {@see MarkSeen}; čte se v kontextu firmy i uživatele.
 *
 * @property string $id
 * @property string $company_id
 * @property string $user_id
 * @property int $seen_seq
 * @property CarbonImmutable $seen_at
 */
final class ConversationRead extends Model
{
    use BelongsToCompany, BelongsToUser, HasUuids;

    public $timestamps = false;

    protected $table = 'conversation_reads';

    protected $guarded = [];

    /** Čas s mikrosekundami. */
    protected $dateFormat = 'Y-m-d H:i:s.uO';

    protected function casts(): array
    {
        return [
            'seen_seq' => 'integer',
            'seen_at' => 'immutable_datetime',
        ];
    }
}
