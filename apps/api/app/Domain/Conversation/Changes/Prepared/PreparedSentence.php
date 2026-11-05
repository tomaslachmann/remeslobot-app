<?php

namespace App\Domain\Conversation\Changes\Prepared;

use App\Domain\Conversation\Actions\KeepChangeSentence;
use App\Domain\Conversation\Actions\ReserveChangeSentence;
use App\Support\Tenancy\BelongsToCompany;
use App\Support\Tenancy\BelongsToUser;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Věta o změnách připravená předem (#461) pro rozhovor uživatele: text, otisk změn, nad kterými
 * vznikla, a kolik pokusů o větu bylo v den firmy `attempted_on`. Mění ji jen
 * {@see ReserveChangeSentence} a {@see KeepChangeSentence}; čte se v kontextu firmy i uživatele.
 * Není to záznam rozhovoru, a tedy ani věc.
 *
 * @property string $id
 * @property string $company_id
 * @property string $user_id
 * @property string|null $fingerprint
 * @property string|null $sentence
 * @property CarbonImmutable|null $prepared_at
 * @property string $attempted_on
 * @property int $attempts
 */
final class PreparedSentence extends Model
{
    use BelongsToCompany, BelongsToUser, HasUuids;

    public $timestamps = false;

    protected $table = 'conversation_change_sentences';

    protected $guarded = [];

    /** Čas s mikrosekundami. */
    protected $dateFormat = 'Y-m-d H:i:s.uO';

    protected function casts(): array
    {
        return [
            'attempts' => 'integer',
            'prepared_at' => 'immutable_datetime',
        ];
    }
}
