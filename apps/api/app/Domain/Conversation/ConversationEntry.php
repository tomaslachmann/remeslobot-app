<?php

namespace App\Domain\Conversation;

use App\Support\Tenancy\BelongsToCompany;
use App\Support\Tenancy\BelongsToUser;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Záznam rozhovoru řemeslníka s parťákem (CONTEXT: Záznam rozhovoru). Vzniká jen přes
 * {@see Conversation}; po zápisu se mění jen doplněním přemýšlení k bloku (#760). Čte se v kontextu
 * firmy i uživatele, jemuž patří.
 *
 * @property string $id
 * @property string $company_id
 * @property string $user_id
 * @property string $local_date
 * @property int $seq
 * @property string $kind
 * @property array<string, mixed> $body
 * @property string|null $proposal_id
 * @property string|null $step_id
 * @property string|null $turn_id
 * @property CarbonImmutable $created_at
 */
final class ConversationEntry extends Model
{
    use BelongsToCompany, BelongsToUser, HasUuids;

    public const ?string UPDATED_AT = null;

    protected $table = 'conversation_entries';

    protected $guarded = [];

    /** Čas s mikrosekundami. */
    protected $dateFormat = 'Y-m-d H:i:s.uO';

    protected function casts(): array
    {
        return [
            'body' => 'array',
            'seq' => 'integer',
            'created_at' => 'immutable_datetime',
        ];
    }
}
