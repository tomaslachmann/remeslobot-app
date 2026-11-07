<?php

namespace App\Domain\Company;

use App\Models\User;
use App\Support\Tenancy\BelongsToCompany;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * Členství uživatele ve firmě s rolí vlastník nebo člen (CONTEXT: Členství).
 *
 * @property string $id
 * @property string $company_id
 * @property string $user_id
 * @property MembershipRole $role
 * @property MembershipState $state
 */
final class Membership extends Model
{
    use BelongsToCompany, HasUuids;

    protected $guarded = [];

    /** Aktivní členství daného uživatele ve firmě z kontextu. */
    public static function activeFor(string $userId): ?self
    {
        if (! Str::isUuid($userId)) {
            return null;
        }

        return self::query()->where('user_id', $userId)->where('state', MembershipState::Active->value)->first();
    }

    /**
     * Uživatelé s aktivním členstvím ve firmě z kontextu.
     *
     * @return list<string>
     */
    public static function activeUserIds(): array
    {
        /** @var list<string> $userIds */
        $userIds = self::query()->where('state', MembershipState::Active->value)->pluck('user_id')->all();

        return $userIds;
    }

    protected function casts(): array
    {
        return ['role' => MembershipRole::class, 'state' => MembershipState::class];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
