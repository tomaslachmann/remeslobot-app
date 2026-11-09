<?php

namespace App\Domain\Conversation\Summaries;

use App\Domain\Conversation\Actions\KeepConversationSummary;
use App\Support\Tenancy\BelongsToCompany;
use App\Support\Tenancy\BelongsToUser;
use App\Support\Tenancy\UserContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Co si parťák pamatuje ze starší části rozhovoru (CONTEXT: Shrnutí rozhovoru, #807). Záznamy
 * `from_seq` až `to_seq` zůstávají, jak jsou. Mění ho jen {@see KeepConversationSummary}; čte se
 * v kontextu firmy i uživatele. Není to záznam rozhovoru, a tedy ani věc.
 *
 * @property string $id
 * @property string $company_id
 * @property string $user_id
 * @property int $from_seq
 * @property int $to_seq
 * @property string $text
 * @property string|null $model_call_id
 * @property CarbonImmutable $composed_at
 */
final class ConversationSummary extends Model
{
    use BelongsToCompany, BelongsToUser, HasUuids;

    public $timestamps = false;

    protected $table = 'conversation_summaries';

    protected $guarded = [];

    /** Čas s mikrosekundami. */
    protected $dateFormat = 'Y-m-d H:i:s.uO';

    /** Shrnutí rozhovoru uživatele z kontextu; `null`, dokud žádné nevzniklo. */
    public static function current(): ?self
    {
        return self::query()->where('user_id', UserContext::active())->first();
    }

    protected function casts(): array
    {
        return [
            'from_seq' => 'integer',
            'to_seq' => 'integer',
            'composed_at' => 'immutable_datetime',
        ];
    }
}
